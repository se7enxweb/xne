<!-- Design, owner order 2026-12-04 ("majorly important"): xne upgrades to Exponential 6.0.15 / main from every
     6.0.x, from eZ Publish 4.x, from eZ Publish 5.x legacy-only and from eZ Publish 5.x hybrid installs. "eZ Publish"
     appears here only as the name of the historical source product. -->

# xne: upgrades from every older line (design)

Status: plan, 2026-12-04. Build state per step: the table in section 9.

Owner order: `xne` must fully upgrade to Exponential 6.0.15 / main from

1. **any Exponential 6.0.x** (6.0.0 to 6.0.14), several steps where needed;
2. **eZ Publish 4.x** legacy installs (3.10 as the start of the chain, 4.0 to 4.7, and the Community Project builds
   2011 to 2014 that ran without Symfony);
3. **eZ Publish 5.x legacy-only** installs (the ezpublish_legacy tree used on its own: 5.0 to 5.4, 2014.11, and the
   5.90 line 2015.01 / 2017.x);
4. **eZ Publish 5.x hybrid** installs (Symfony `ezpublish/` + `ezpublish_legacy/` in one project): the legacy part is
   taken out into a standalone Exponential 6.0.15 install.

The same rules as for every xne upgrade hold: a plan and a dry run first, a verified backup before anything changes,
an automatic rollback on any failure, a journal and resume, and the kernel's own features called where they exist
(design.md, section 6). The domain knowledge comes from the kernel documentation, which this design follows step by
step and does not repeat: chapter 11 (upgrading), 14 (migrating from 4.x), 15 (migrating from 5.x legacy) and 17
(migration reference) of `doc/eng-us/install/` in the kernel repository.

---

## 1. Source products and how xne tells them apart

`xne detect` gains a `product` block: `{id, name, version, line, schema_version, layout, legacy_root, project_root,
evidence[]}`. The database's version row decides the SQL chain; the tree decides the layout.

| `product.id` | Tree evidence | Version from |
|---|---|---|
| `exponential` | `lib/version.php` major 6, the kernel's `bin/php/console` | `lib/version.php`, `ezsite_data` |
| `ezpublish4` | `lib/version.php` major 3 (3.10 only) or 4, no `ezpublish/` above | `lib/version.php` (`VERSION_ALIAS`), `ezsite_data` |
| `ezpublish-cp` | `lib/version.php` major 5 with state `alpha1` (2011.x to 2013.x builds) or major 2011 to 2014 (the 2014.x builds name the year), `VERSION_ALIAS` 5.0 to 5.4; Community Project edition string | `VERSION_ALIAS`, `ezsite_data` (the real schema line) |
| `ezpublish5-legacy` | legacy tree alone with major 5 (5.0 to 5.4) or 5.90 (2015.01, 2017.x: `VERSION_ALIAS` 5.90 / 2017.08 / 2017.12 ...) | `VERSION_ALIAS`, `ezsite_data` |
| `ezpublish5-hybrid` | a project root with `ezpublish/EzPublishKernel.php` or `ezpublish/config/ezpublish.yml` (or `app/` + `ezpublish_legacy/` of later bridges) and `ezpublish_legacy/lib/version.php`; `composer.json` requiring `ezsystems/ezpublish-kernel` / `ezsystems/ezpublish-legacy`, `extra.symfony-app-dir` | the legacy tree's `lib/version.php`, `ezsite_data` |

- `--root` may name the hybrid project root or its `ezpublish_legacy/`; both resolve to the same product, with
  `project_root` and `legacy_root` filled in.
- A CP build's `lib/version.php` says 5.0.0alpha1 for builds from 2011.9 to 2013.01; the schema line is read from
  `ezsite_data` (`ezpublish-version`) and, when that row is missing or odd, from the schema itself (marker tables and
  columns per line, section 3.2). A `5.4.0alpha1` there is normal for a 5.4 database.
- Anything older than 3.10 is refused with the fix the kernel documentation gives (bring the site to 3.10 with the old
  3.10 release first). eZ Platform / Ibexa (no legacy tree) is refused and pointed to chapter 16.
- Engines: MySQL / MariaDB and PostgreSQL carry the whole historical chain. SQLite and MongoDB start at 6.0.1 / 6.0.14,
  so for them only the `exponential` product applies. Oracle: the `ezoracle` chain ends at 5.3; xne plans it and
  blocks with trap `oracle-legacy-chain` until it is written as tested code (section 8).

## 2. The method: `migrate` (a new tree, then a swap)

A file patch fits a release-to-release step inside one line. Across products and a decade of releases it does not:
a 4.x tree has thousands of files the 6.0.15 tree has not, its `share/filelist.md5` (where present) describes another
product, and a hybrid has another layout. The plan therefore picks the method `migrate` for every product but
`exponential`:

1. **Stage**: the release (the same source ranking, store and verification as today, `Release::ensure`) is unpacked
   into `<root>.xne-stage-<backup id>` next to the install, on the same file system (a rename must be atomic).
2. **Libraries**: the kernel's own `upgrade.php --stages=libraries` (Composer) runs in the stage, with the release's
   composer.json merged with the site's extension packages (`ComposerMerge`, section 4).
3. **Carry over** (section 4): settings, designs, the site's own extensions, `var/` storage, `config*.php`; caches never.
   Every carried file is listed with its checksum in the journal.
4. **Database** (section 3), against the site's database, after the verified dump.
5. **Kernel**: the stage's `upgrade.php --apply` (6.0.15 steps), autoloads, cache clears, as for every xne upgrade,
   run in the stage with the site's settings.
6. **Health check in the stage** (CLI bootstrap, `exp:checkclasses`, the kernel's upgrade status, the content counts
   of section 6).
7. **Swap**: `rename(<root>, <root>.xne-old-<backup id>)`, `rename(stage, <root>)`. The document root keeps its path,
   the web server needs no change. A hybrid is not swapped: section 5.
8. **Health URLs** after the swap, then maintenance off.

**Backup and rollback.** The files backup of a migration is the old tree itself: it is moved aside whole, never
written, and its listing (path, size, sha256) is taken and verified before step 4. The database dump is made and
read back as today. Rollback = database restore + `rename(<root>, <stage-failed>)` + `rename(<root>.xne-old-…,
<root>)`, which is byte-exact by construction; before the swap a rollback is only the database restore (the old tree
was never touched). Nothing is deleted: a failed stage stays as `<root>.xne-failed-<id>` for inspection, removed
only by a person, with the guarded removal of the server.

**Journal and resume.** Each step writes its state to the backup's `journal.json` (`step`, `state`, `started`,
`ended`, `detail`). A run that died (power, OOM, SSH) is found by `xne upgrade --resume` and continues after the last
`done` step, or `xne rollback` takes it back; the lock and the journal decide, never a guess. The database steps are
recorded per SQL file and per script, so a resume never applies a file twice (the documentation's rule 14.14).

## 3. The database

### 3.1 Preflight (read only, part of `xne plan`)

- **Charset and engine** (MySQL): tables not InnoDB, tables / columns not UTF-8, the database default, the site's
  `i18n.ini [CharacterSettings] Charset` and `[DatabaseSettings] Charset`, `innodb_large_prefix` / row format (a
  `utf8mb4` index over 191 characters needs DYNAMIC rows).
- **The three queries of 14.5.3**: duplicate object remote ids, duplicate digest addresses, users without
  `ezuser_setting`. Each finding becomes a trap with its documented fix, and the fix is a step (below), not a
  manual task.
- `SELECT COUNT(*) FROM ezimage` (decides `updateimagesystem.php`), language count (decides `restorexmlrelations.php`),
  shop orders (decides `updateordernumber.php`), DFS in use (cluster files, `cleanupdfscache.php`).
- PostgreSQL: encoding UTF8, `pgcrypto` available.
- Tables the target does not know (Symfony sessions, bundles, a started eZ Platform update): listed, left alone.
  An `ezsite_data` of `6.13.0` (eZ Platform's 5.4-to-6.13 file was applied): trap `platform-613-applied`, plan
  continues with the version row treated as 5.4 (chapter 15.3).

### 3.2 The chain (`xne` data file `data/legacy-chain.json`, tested)

| Phase | What | Rule |
|---|---|---|
| C | charset / table type | MySQL: MyISAM → InnoDB (`ezconvertmysqltabletype.php --newtype=InnoDB`, run by the stage's kernel); latin1 → `utf8mb4` (`ezconvertdbcharset.php --collation=utf8mb4_unicode_ci`; a site whose own charset was utf-8 but stored it in latin1 columns is converted through binary, not re-encoded); `ALTER DATABASE … utf8mb4` before any file creates a table. Tables already in `utf8` (3-byte) stay, unless `charset_convert=all`. |
| A0 | `updateimagesystem.php` | only when `ezimage` has rows and the site is below 4.1, before the 4.1 file |
| A | the SQL files | every `update/database/<engine>/<x.y>/dbupdate-*` from the site's schema version to `6.0/dbupdate-5.4.0-6.0.0.sql` (PostgreSQL `dbupdate-5.4-to-6.0.sql`), in order, whole, stop at the first error. Patch-release blocks `-- START: from X` … `-- END: from X` are left out when the site's version is X or later (the site applied them with that patch release). `unstable/` only for a site on a pre-release of that line. The fixes of the preflight are applied where the documentation puts them (remote-id index after `fixobjectremoteid.php --mode=a`; digest duplicates before the 4.1 file). DFS: the `dbupdate-cluster-*` files of 4.7 (only the `ezdfsfile` statement), 5.2 and 5.4 against the cluster database. |
| B | repair scripts | the `update/common/scripts/<x.y>/` scripts of every line passed, in version order, against the finished schema, with the conditions and options of the table in 14.5.6 (dry run first where a script has one; `addlockstategroup.php` once; `deduplicatecontentstategrouplanguage.php` required after 5.0) |
| K | the kernel | `upgrade.php --apply` of the target: every 6.0.x step (it covers `dbupdate-6.0.0-6.0.15.sql` and the 6.0 scripts, idempotent) |
| U | users | accounts without `ezuser_setting` get the row (the kernel's step / `createmissingusersettings.php`), hashes stay and are rewritten at sign-in (`UpdateHash`) |

The statements run through xne's own PDO drivers (MySQL, PostgreSQL) with the statement splitter the SQL path already
uses, each file in the journal with its duration. The scripts and the kernel run as the install's owner with the
chosen PHP (section 7).

### 3.3 Exponential 6.0.x

The kernel's `exp:upgrade` is the path for every 6.0.x site (it reads the database's state, not the version number).
For a target without `upgrade.php` (a 6.0.x to 6.0.y step below 6.0.15) the existing SQL path applies. New here:
every 6.0.0 to 6.0.14 start is planned and tested to main and to v6.0.15 directly; where a direct step fails in the
fixtures, the plan chains (`6.0.a → 6.0.14 → main`) with one backup and one rollback for the whole chain.

## 4. Settings, extensions, designs, storage

**Carried over** (14.7, 15.5): `settings/override/`, `settings/siteaccess/<each>/`, `config.php`,
`config.cluster.php`, the site's own designs (`design/<x>` that the target does not ship), the site's own extensions,
`var/<VarDir>/storage/` and `var/storage/packages/` (copied, or for a large storage moved back on rollback: setting
`storage=copy|move`, default `copy` up to `storage_copy_max_gb`, else `move` with the move journaled), symlinks
followed (`cp -L`). Never carried: `settings/*.ini` (the new defaults are code), caches, `var/autoload`, `var/cache`,
the old kernel, built-in extensions.

**Settings conversion** (written through `IniEdit`, the INI conventions, each change listed in the plan):

| Old | New |
|---|---|
| `DatabaseImplementation=ezmysql` | `ezmysqli` |
| `Charset` other than `utf-8` (site.ini, i18n.ini) | `utf-8` once the database is converted |
| `ActiveExtensions[]` with `ezdhtml`, `ez_network`, removed or deprecated ones | mapped (below), unknown ones kept and flagged |
| the admin siteaccess `[DesignSettings]` | taken from a fresh admin siteaccess of the target (`xne defaults` logic) |
| admin `override.ini` user-tab blocks of 4.6 (`[window_controls]`, `[windows]` on `ezusernavigationpart`) | removed |
| `ezjscore.ini` YUI keys | removed |
| `*.ini.append` and `*.ini.php` | renamed to `*.ini.append.php` with the INI header |
| override blocks without `Priority` | listed (warn): blocks are sorted by `Priority` since 2026-07 |
| `[HTMLForms] Secret` missing (always in a hybrid) | a long random value written (never printed) |
| hybrid: Symfony values legacy never had (database, VarDir, AnonymousUserID, PathPrefix, IndexPage, RootNode, image variations, ImageMagick, DFS) | translated from `ezpublish.yml` / `parameters.yml` / `config.yml` (table 15.6), siteaccess list and matching from the YAML (table "Siteaccesses") |

**Extensions** (`data/legacy-extensions.json`, built from the App Store / OSL status list `statuses.json` and chapter
15.5, refreshed from Packagist when online, a snapshot shipped with xne):

| Kind | Action |
|---|---|
| built into the kernel (`ezjscore`, `ezoe`, `ezformtoken`) | not carried; the target's copy |
| default-installed package (`ezflow`, `ezodf`, `ezmultiupload`, `ezwebin`, `ezstarrating`, `ezgmaplocation`, ...) | not carried; the release's package |
| renamed / replaced (`ezdhtml` → `ezoe`, `ezie` → `expimageeditor`, `ezscriptmonitor` → `expqueue`, `ezwt` → website sidebar, `ezprestapiprovider` → `ezprestapi`, ...) | not carried; the replacement activated, the old name removed from `ActiveExtensions` |
| Supported / Approved / Community package | `composer require se7enxweb/<name>` through the libraries stage instead of the old folder |
| deprecated without a replacement, `ez_network` | removed from `ActiveExtensions`, folder kept in the old tree |
| unknown (the site's own) | carried, `php -l` with the target PHP and `exp:checkclasses` in the stage; a fatal error blocks with the file and line (a parse error stops the whole site) |

## 5. The hybrid

- The hybrid project is **read only** to xne. The standalone install is built at `--into=<dir>` (required; xne
  proposes `<project parent>/<project name>-exponential`), from `ezpublish_legacy/` as the carry-over source.
- `ezpublish.yml`, `parameters.yml`, `config*.yml` are parsed by a small YAML subset reader in xne (no Symfony needed);
  every value written into the INI files is listed in the plan with its source line.
- The database is shared with the old project. Default: the migration runs on the database itself, and the plan says
  the hybrid front end stops working at that moment (trap `hybrid-shared-database`, `warn`). Option
  `--database-copy=<name>`: the dump is restored into a new database (`xne_`-prefixed name not required, but must not
  exist), the new install points at it and the old site keeps serving until the switch.
- The document root: the hybrid serves from `<project>/web`. xne prints the virtual host change (document root to
  `--into`, rewrite rules from chapter 8) and, on Plesk, the `plesk bin site --update` line; it does not change the
  web server itself (`xne` never changes how a site is served outside an upgrade). After the switch,
  `xne finalize --root=<into>` runs the health URLs.
- The Symfony side is left in place and listed in the plan: bundles in `src/`, routes, Twig templates, REST v2
  extensions (`symfony.inventory` in `--json`), each with "rewrite as an extension or drop" (chapter 15.4). Field types
  only the Symfony side had (`ezrichtext`) are a `block` trap with the fix of chapter 15.8.

## 6. Checks after a migration (the health check, extended)

Before the swap, in the stage, and again after it: the CLI bootstrap; `exp:checkclasses`; the kernel's upgrade status
(nothing pending); content counts equal before and after (`ezcontentobject` by status, `ezcontentobject_tree`,
`ezuser`, `ezurlalias_ml`, `ezimagefile`); the version row `6.0.15stable` (or main's); every siteaccess resolves
(`eztemplatecheck.php -s<sa>` for the public ones). After the swap: the health URLs (front page 200, the admin's
login page 200).

## 7. PHP

The old site ran on PHP 5.x / 7.x; the target needs 8.0 or newer. `Kernel::selectPhp()` already picks a PHP for the
target; the plan adds `php.jump` = `{from (the web server's PHP of the old site), to, guidance[]}`: the vhost's PHP
must change at the swap (Plesk: the line to switch the domain's handler; others: the `.htaccess`/FPM pool line), the
PHP 8 breaks to look for in the site's own extensions (chapter 14.9 table), and `php -l` / `exp:checkclasses` results
of the carried extensions. A missing PHP extension blocks as today (`php-extension-missing`).

## 8. Limits (written into the compatibility table of the guides)

| Source | Engines | Note |
|---|---|---|
| Exponential 6.0.0 – 6.0.14 | MySQL/MariaDB, PostgreSQL, SQLite (6.0.1+), MongoDB (6.0.14) | file patch or git, kernel `exp:upgrade` |
| eZ Publish 3.10, 4.0 – 4.7 | MySQL/MariaDB, PostgreSQL | migrate; Oracle planned, blocked until tested |
| Community Project 2011 – 2014 (legacy-only) | MySQL/MariaDB, PostgreSQL | migrate |
| eZ Publish 5.0 – 5.4, 2015.01, 2017.x legacy-only | MySQL/MariaDB, PostgreSQL | migrate |
| eZ Publish 5.x hybrid | MySQL/MariaDB, PostgreSQL | migrate into `--into`; Symfony code is not converted |
| 3.9 and older, eZ Platform / Ibexa | – | refused, with the documented path |

## 9. Build plan and state

Small steps, each with unit tests (`tests/php/`) and, where it touches real releases, an integration test.

| # | Step | Tests | State |
|---|---|---|---|
| L1 | `Product` detection (5 products, evidence, CP version quirks, hybrid roots); `xne detect` / `plan` show it | `ProductTest` on generated trees of each kind | |
| L2 | `data/legacy-chain.json` + chain planner: SQL files, patch-marker blocks, unstable, cluster files, scripts with conditions | `LegacyChainTest` against the kernel's real `update/` tree | |
| L3 | preflight queries + charset/engine report as traps | `LegacyPreflightTest` (SQLite stand-in for the logic, real MySQL/PG in integration) | |
| L4 | `data/legacy-extensions.json` from the OSL list + extension classifier | `LegacyExtensionsTest` | |
| L5 | settings conversion (INI rewrite list) + hybrid YAML reader and translation | `LegacySettingsTest`, `HybridYamlTest` | |
| L6 | method `migrate`: stage, carry over, swap, rollback by rename, journal + `--resume` | `MigrateFlowTest` (fake releases, SQLite fake "legacy" tree, forced failures after every step, byte-exact rollback) | |
| L7 | database runner for the chain (journal per file/script) | integration | |
| L8 | fixtures in containers: 4.7, CP 2014.11, 5.4 legacy-only, 5.4 hybrid, Exponential 6.0.0, 6.0.7, 6.0.14 on MariaDB and PostgreSQL; upgrade, front page, admin login, counts, edit + publish round trip, rollback byte-exact | GitHub Actions job `legacy` (matrix) + the gated run on cluster | |
| L9 | guides EN + DE per source product, compatibility table, troubleshooting | `DocsTest` | |

**Fixtures** (`tests/integration/legacy/`): each source is built without running its old PHP: the release tree from
its tag (`ezsystems/ezpublish-legacy` tags 4.0.0 – 4.4.0, the CP tags 2011.9 – v2014.11.x, branches stable-4.5 –
stable-5.4 for releases without a public tag, `ezsystems/ezpublish-community` v2014.11.0 for the hybrid project,
`se7enxweb/exponential` v6.0.0 – v6.0.14), its database from that tree's own `kernel/sql/<engine>/kernel_schema.sql` +
`cleandata.sql` (+ the demo data where the release ships it), its `ezsite_data` row as the release wrote it, and
settings as the setup wizard of that release wrote them (generated from a template per release line). A seeded set
of content (folders, articles with images, a user) is added through SQL with stored files under `var/`, so the counts
and the image paths are real. The upgraded site then runs on PHP 8.x in the container; the checks of section 6 run
there plus an edit + publish through the kernel's CLI (`exp:content:*`) and the admin login over HTTP.

## 10. Coordination

The installer agent calls `xne plan|upgrade --root=<old> [--into=<new>] --json` for every source; the `--json` result
gains `product` and, for `migrate`, `stage`, `swap`, `old_tree`, `journal`. Exit codes are unchanged.

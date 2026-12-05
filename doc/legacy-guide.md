# Upgrading older installs to Exponential 6.0.15 with xne

Last verified: see the table "What is tested" (section 7).

This guide takes an install of an older line to Exponential 6.0.15 (or the main branch) with one command. It covers
four kinds of source, each in its own section:

1. [Exponential 6.0.0 to 6.0.14](#1-exponential-600-to-6014)
2. [eZ Publish 3.10 and 4.x](#2-ez-publish-310-and-4x-and-community-project-builds) (also Community Project builds 2011 to 2014)
3. [eZ Publish 5.x, legacy only](#3-ez-publish-5x-legacy-only)
4. [eZ Publish 5.x hybrid (Symfony + legacy)](#4-ez-publish-5x-hybrid-symfony--legacy)

"eZ Publish" names the historical product the site comes from; what it becomes is Exponential. The design behind
this guide is [legacy-upgrades.md](legacy-upgrades.md); the background for each step is in chapters 11, 14, 15 and 17
of the Exponential installation documentation (`doc/eng-us/install/`).

## Before you start (every source)

- **Rehearse on a copy.** Make a copy of the site (files and a database dump restored under another name) and run
  everything here on the copy first. Never try a migration for the first time on a live site.
- **Root or the owner.** Run xne as root (it runs the site's own tools as the owner of `index.php`) or as the owner.
- **PHP.** Exponential 6.0.15 needs PHP 8.0 or newer with `pdo_mysql` or `pdo_pgsql`. xne picks a PHP the target
  accepts for the kernel's tools; the web server's PHP for the site must change to one too (the plan says which).
- **Space.** A migration builds the new tree next to the old one (same folder, same file system) and copies `var/`:
  plan for the size of the install twice, plus the database dump.
- **Database.** MySQL / MariaDB or PostgreSQL for eZ Publish sources. The PostgreSQL server needs the `pgcrypto`
  extension (package `postgresql-contrib`).

## The commands (the same for every source)

```bash
xne detect --root=/var/www/vhosts/example.com/doc/www.example.com           # what the install is: "product"
xne plan   --root=... --channel=main                                         # every step, nothing changed
xne upgrade --root=... --channel=main --dry-run                              # the same, through the upgrade command
xne upgrade --root=... --channel=main                                        # backup, upgrade, health, auto-rollback
xne rollback --root=...                                                      # back to the state before
```

Until 6.0.15 is released as a tag, the target is the main branch (`--channel=main`); afterwards `--to=v6.0.15`.
`--json` gives one JSON object for scripts (the installer uses it).

## 1. Exponential 6.0.0 to 6.0.14

The normal xne upgrade: the release's files are written over the install (file patch) or a git checkout is moved
forward, and the kernel's own `exp:upgrade` brings the database from whatever 6.0.x state it is in to 6.0.15. One step
from any 6.0.x; see [upgrade-guide.md](upgrade-guide.md) for the details (local edits, Composer, git).

## 2. eZ Publish 3.10 and 4.x (and Community Project builds)

`xne detect` says `product: ezpublish4` (or `ezpublish-cp` for a Community Project build) and `method: migrate`.

What happens, in order:

1. **Backup.** The database is dumped and read back (verified). The old tree is listed file by file (size and
   checksum). Nothing is changed before this succeeds.
2. **A new tree** is made next to the install (`<root>.xne-stage-<id>`): the release, then from the old tree
   `settings/override`, `settings/siteaccess`, `config.php`, `config.cluster.php`, `var/` without its caches, the
   site's own designs and its own extensions. Old built-in extensions are not carried: the release brings its own
   (table "Extensions" below).
3. **Settings** are brought up to date in the new tree (table "Settings" below); the plan lists every change.
4. **Libraries**: the kernel's libraries stage runs Composer in the new tree.
5. **Database**, in the order of the Exponential documentation (14.5):
   - MyISAM tables to InnoDB, a non-UTF-8 database to UTF-8 (the kernel's `ezconvertmysqltabletype.php` and
     `ezconvertdbcharset.php`);
   - every update file from the database's version to 6.0.0, whole and in order (`update/database/<engine>/`), with
     `updateimagesystem.php` before the 4.1 file when `ezimage` has rows;
   - the repair scripts of every version passed (`update/common/scripts/`), against the finished schema;
   - the kernel's `exp:upgrade` from 6.0.0 to 6.0.15.
6. **Health in the new tree**: the CLI starts, the content counts (objects, nodes, users, classes) are the same as
   before, the database records 6.0.15, the kernel reports nothing pending.
7. **Swap**: the old tree becomes `<root>.xne-old-<id>`, the new tree takes its place. The document root does not
   change.

If anything fails, xne restores the database and puts the old tree back (`<root>.xne-failed-<id>` keeps the new
one for a look). The old tree is never written, so a rollback gives it back byte for byte.

**After the migration**

- Switch the site's PHP to 8.x if the plan said so (Plesk: Websites & Domains > PHP).
- Check the front page and the admin login of every siteaccess.
- Read the plan's warnings: YUI keys, old admin override blocks, override blocks without `Priority`.
- Your own extensions were checked with `php -l` and `exp:checkclasses`; port what they list to PHP 8
  (chapter 14.9 of the documentation).
- The old tree stays as `<root>.xne-old-<id>` until you remove it yourself, once the site is checked.

## 3. eZ Publish 5.x, legacy only

The legacy tree used on its own: 5.0 to 5.4, Community Project 2013.x and 2014.x without Symfony, and the 5.90 line
(2015.01, 2017.x). `xne detect` says `ezpublish5-legacy` or `ezpublish-cp`. Everything works as in section 2; a 5.4
database needs only the 5.4-to-6.0.0 file before `exp:upgrade`, and the 5.x repair scripts run as the documentation's
15.7 step 7 asks.

## 4. eZ Publish 5.x hybrid (Symfony + legacy)

A project with `ezpublish/` (or `app/`), `ezpublish_legacy/`, `web/` and `src/`. `xne detect` says
`ezpublish5-hybrid` whether `--root` names the project or its `ezpublish_legacy/`.

- **The project is never written.** The standalone Exponential install goes into a new folder you name:

  ```bash
  xne plan    --root=/srv/project --channel=main --into=/srv/project-exponential
  xne upgrade --root=/srv/project --channel=main --into=/srv/project-exponential
  ```

- **What Symfony injected** into the legacy kernel is written into the new install's INI files (chapter 15.6): the
  database (Doctrine connection), the form token secret (`secret`), `VarDir`, the siteaccess list, the default
  siteaccess, the matching (`URIElement`, `Map\URI`, `Map\Host`, `HostElement`; other matchers are listed for you) and
  the languages of each siteaccess. The password and the secret are read when they are written and never printed.
- **The shared database.** The new install uses the project's database. Once the migration has run, the Symfony front
  end of the old project no longer works with it: switch the web server's document root to the `--into` folder right
  afterwards (the result says how). The Symfony side (bundles in `src/`, routes, Twig templates) is listed in the plan
  and stays in the project: rewrite what you need as extensions (chapter 15.4).
- **Rollback** moves the new install aside and restores the database; the project was never changed.

## 5. Extensions

| What the old site has | What xne does |
|---|---|
| `ezjscore`, `ezoe`, `ezformtoken` | the release's own copies (in the kernel) |
| an extension the release installs (`ezwebin`, `ezflow`, `ezodf`, `ezmultiupload`, `ezstarrating`, `ezgmaplocation`, `eztags` ...) | the release's package; the old folder is not carried |
| `ezdhtml` | replaced by `ezoe` (since 4.1) |
| a renamed or superseded extension (`ezscriptmonitor` -> `expqueue`, `ezwt` -> `expwt`, `ezprestapiprovider` -> `ezprestapi`, `ezie` -> `expimageeditor` ...) | the successor is required and activated, the old name leaves `ActiveExtensions` |
| an official package (`ezfind`, `ezcomments`, `ezsi`, App Store extensions ...) | `composer require se7enxweb/<name>` in the libraries stage |
| `ez_network` | removed from `ActiveExtensions`; it tied the site to a support service that is gone |
| anything else (your own) | carried over as it is, checked with `php -l` and `exp:checkclasses` |

The list comes from the official status list of Exponential packages and ships with xne (`data/legacy-extensions.json`).

## 6. Settings

| Old | New |
|---|---|
| `DatabaseImplementation=ezmysql` | `ezmysqli` |
| `*.ini.append`, `*.ini.php` | renamed to `*.ini.append.php` with the INI header |
| `ActiveExtensions[]` | as in section 5, the order kept |
| `[HTMLForms] Secret` missing or short | a new random value (6.0.15 refuses a POST without a valid form token) |
| `Charset` other than `utf-8` | `utf-8`, after the database was converted |
| YUI keys in `ezjscore.ini`, `[window_controls]` / `[windows]` admin override blocks | listed as warnings: remove them |

## 7. Compatibility and limits

| Source | MySQL / MariaDB | PostgreSQL | SQLite / MongoDB | Oracle |
|---|---|---|---|---|
| Exponential 6.0.0 to 6.0.14 | yes | yes | yes (SQLite from 6.0.1, MongoDB 6.0.14) | yes (6.0.15 kernel steps) |
| eZ Publish 3.10, 4.0 to 4.7 | yes | yes | no chain: migrate on MySQL / PostgreSQL first | refused (trap), planned |
| Community Project 2011 to 2014, legacy only | yes | yes | no | refused |
| eZ Publish 5.0 to 5.4, 2015.01, 2017.x legacy only | yes | yes | no | refused |
| eZ Publish 5.x hybrid | yes | yes | no | refused |
| eZ Publish 3.9 and older | refused: bring the site to 3.10 with the 3.10 release first | | | |
| eZ Platform / Ibexa (no legacy tree) | not detected as a source: see chapter 16 of the documentation | | | |

**What is tested** (integration tests on throwaway installs, each with an exact rollback): see
[testing.md](testing.md), section "Migrations".

**Not converted:** Symfony code (bundles, Twig templates, routes), the `ezrichtext` field type (blocked: convert it on
the old site first, chapter 15.8), the database cluster handlers `eZDBFileHandler` / `eZFS2FileHandler` (blocked: move
the files back with `clusterize.php -u` on the old site first).

## 8. Troubleshooting

| Message | What to do |
|---|---|
| `trap legacy-duplicate-digest-addresses` | keep the oldest row of each address on the old site (the DELETE in chapter 14.5.3), plan again |
| `trap legacy-charset-mixed` | tables in latin1 while the site says utf-8: find out how the bytes were stored (a page with non-ASCII text), convert on a copy, plan again |
| `trap legacy-pg-pgcrypto` | install the PostgreSQL contrib package on the database server |
| `trap legacy-ezrichtext` | convert `ezrichtext` fields to `ezxmltext` on the old site (chapter 15.8) |
| `trap legacy-db-cluster` | `php bin/php/clusterize.php -u` on the old site, then plan again |
| `database: the database has no readable version row` | check the schema (chapter 11.2) and pass `--schema-version=<x.y.z>` |
| `the update chain of mysql stops at ...` | the release's `update/database` tree is incomplete; report it, do not run files by hand |
| `<script> failed (exit n)` during the repair scripts | the migration was rolled back; the script's output is in the result; fix the data on the old site (or report it) and run again |
| `health: <table> had n rows before ...` | a step lost or added content: the migration was rolled back; report it with the backup id |
| `a hybrid project is left as it is: name the folder ... with --into` | add `--into=<new folder>` |
| `ROLLBACK FAILED` | stop; tell a person at once with the backup id: the dump is in the backup folder, the old tree is `<root>.xne-old-<id>` |

Never repair a half-finished run by hand: let xne roll back, fix the cause, and run again.

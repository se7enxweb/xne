# Testing xne

Last verified: 2026-11-28 (xne 0.3.0.14)

The tests are plain PHP (no PHPUnit): `tests/run.php` runs every `tests/php/*Test.php` and, when `XNE_IT_DIR` is
set, every `tests/integration/*Test.php`. Each file returns a map "test name" => callable; a test passes when it
returns without throwing. `php tests/run.php <filter>` runs the tests whose "Suite: name" contains the filter.
Exit 0 only when every test passes. The rule: **fix the code, never the tests.**

## Unit and fake-release tests (any node, no network)

```bash
make test                                # = php tests/run.php
```

| Suite | Covers |
|---|---|
| `LauncherTest` | the launchers start xne, pass the arguments through (also a path with spaces) and return its exit code |
| `DocsTest` | doc/cli.md holds the exact `xne help` text of every command and explains every option |
| `CoreTest` | versions (6.0.4.10 after 6.0.4.9, pre-releases), the INI reader, filelist.md5, settings precedence, the option parser, `php -l` of every file and a PHP 7.4 syntax guard |
| `TarTest` | the tar.gz writer and reader (long names, links, binary, empty files), damaged archives |
| `DbTest` | the SQL splitter, database settings with siteaccesses, the SQLite backup/verify/restore round trip, refusing Oracle/MongoDB |
| `DbStreamTest` | the database backup in bounded memory: a table of `XNE_TEST_STREAM_MB` (300) MB dumped, verified and restored, each step in a child PHP with `memory_limit=128M` whose peak RSS must stay under `XNE_TEST_STREAM_RSS_MB` (256), and the fingerprint equal after the restore. Runs only against a server named by `XNE_TEST_PGSQL` / `XNE_TEST_MYSQL` (JSON settings; the database name must start with `xne_test_`, it is emptied); CI job `stream` |
| `PlanTest` | the file diff (add, update, local edit, retire, kept, protected, shared), channels, the SQL file chain |
| `LibrariesTest` | a fake kernel (upgrade.php and upgradestatus.php stand-ins with the kernel's stage order rule) reporting its libraries stage pending with an unchanged composer.lock: the plan puts libraries before database, the upgrade runs it, `xne rollback` and an automatic rollback give back files, vendor/ and database exactly, an extension folder Composer added for a dependency (named only by the install's composer.lock afterwards) is moved aside by the rollback, and `libraries=skip` leaves it out |
| `GuardTest` | **the safety grep**: no `unlink`, `rmdir`, shell or `rm` anywhere except the guarded functions of `Guard.php`; `rename` only for atomic writes; the guard's refusals |
| `ProductTest` | the source product of a tree: Exponential 6.x (6.0.0 still says edition eZ Publish), eZ Publish 3.10 (the EZ_SDK_ defines) and 4.x, Community Project builds (5.0.0alpha1, the year builds), 5.x and 5.90 legacy-only, a hybrid project found from its root or its ezpublish_legacy/; 3.9 and unknown newer lines refused |
| `LegacyChainTest` | the historical chain from a tree with the kernel's update/ file names: phase A from any version to 6.0.0 (never 6.0.0-6.0.15, 6.12, 7.x, unstable/), updateimagesystem before the 4.1 file, the DFS cluster files, the repair scripts with their conditions, the remote-id index after fixobjectremoteid, a pre-release (5.0.0alpha1) run tolerant, a broken chain refused; with `XNE_TEST_KERNEL_TREE` the kernel's real tree (14 files from 3.10) |
| `LegacyExtensionsTest` | the extension map from the official status list: kernel, release-installed, replaced (with the successor activated in place), package, removed, the site's own; the new ActiveExtensions order |
| `MigrateFlowTest` | the migrate method end to end on a fake release and a fake 4.4 install (an SQLite stand-in for the chain): plan and dry run change nothing, the swap with the old tree kept whole, carried and not carried paths, settings (renames, ActiveExtensions, a secret never printed), the repair scripts, the journal, `xne rollback` exact; forced failures after stage, libraries, chain, kernel, health and swap, and a failing repair script, each rolled back exactly; the guarded swap refuses folders xne did not make |
| `FlowTest` | end to end through `bin/xne` on fake releases (a `local_source` folder) and SQLite installs: plan `--json`, dry run changes nothing, upgrade with a local edit kept aside, rollback exact (files and database fingerprints), a failing SQL update file rolled back, forced failures after files/finish/health rolled back, a failing kernel tool, a blocking trap (exit 3) and `--accept`, channels, rotation, `--json` of every command, and PHP 7.4 when `/opt/plesk/php/7.4` exists |

## Continuous integration (GitHub Actions)

`.github/workflows/ci.yml` runs on every push and pull request:

| Job | Runner | What |
|---|---|---|
| unit | ubuntu-24.04 with PHP 7.4 and 8.5, windows-2022 with PHP 8.1, windows-2025 with PHP 8.5 | `php -l` of every file, the whole unit suite (`php tests/run.php`), and on Windows `xne.bat` and `xne.ps1` started by hand |
| stream | ubuntu-24.04, PHP 7.4 and 8.5, PostgreSQL 17 and MySQL 8.4 service containers | `DbStreamTest`: the backup of a 300 MB table in bounded memory on both servers |
| real release | windows-2022 and windows-2025, PHP 8.5 | the integration fixture on Windows: Exponential v6.0.13 and v6.0.14 from GitHub, `composer install`, SQLite installs; 6.0.13 -> 6.0.14 planned, dry-run, upgraded through the SQL path and rolled back exactly (files and database fingerprints); 6.0.14 -> main (6.0.15) planned, dry-run, upgraded and rolled back exactly. Exponential's own Windows CI runs the same 6.0.14 -> main upgrade and rollback through xne on every kernel push ([a green run](https://github.com/se7enxweb/exponential/actions/runs/45867228580)) |

On Windows, upgrades from 6.0.13 to 6.0.14 and from 6.0.14 to 6.0.15 run in CI on Windows Server 2022 and 2025,
each with an exact rollback (files and database): [xne CI](https://github.com/se7enxweb/xne/actions/runs/45848213473),
[Exponential's Windows CI](https://github.com/se7enxweb/exponential/actions/runs/45867228580). The kernel fixes that made the 6.0.15 upgrade
pass there are tracked in exponential#377.

`LauncherTest` runs on every platform: on Linux `bin/xne`, on Windows `bin\xne.bat` (cmd) and `bin\xne.ps1`
(Windows PowerShell and PowerShell 7), each with an install path that holds spaces, `--json`, and a usage error that
must come back as exit 2. `DocsTest` keeps [cli.md](cli.md) equal to `xne help`.

## Integration tests (a test machine)

Real releases from GitHub on throwaway installs, with throwaway databases on local test instances: an SQLite file,
MariaDB on 127.0.0.1:3306, PostgreSQL 16 on the 5432 socket. Database names are always `xne_test_<run>_<name>`; the
fixture refuses any other name. Never a production database.

```bash
cd <the xne package>
# one test group at a time, each only while load1 is under 26 (XNE_IT_GATE), at the lowest CPU and I/O priority:
systemd-run --unit=xne-it --collect -p Nice=19 -p IOSchedulingClass=idle \
  --setenv=XNE_IT_DIR=/srv/xne-test --setenv=XNE_IT_PHP=/usr/bin/php --setenv=XNE_IT_RUN=r1 \
  --working-directory="$PWD" tests/integration/run-gated.sh /srv/xne-test/log-r1.txt
grep -E '^(PASS|FAIL|GATED)' /srv/xne-test/log-r1.txt   # last line: GATED RUN PASS n/n
```

`XNE_IT_WAIT_CMD=<command>` replaces the built-in load gate with a command that returns once the machine may run a
test. Sites on the same machine come first: never run the suite without a gate, and never two runs at once.

| Test | Proves |
|---|---|
| seeds | v6.0.14 and v6.0.13 plain-file seeds (release tarball + `composer install`), a v6.0.14 git seed (blobless clone, main's blobs fetched) |
| sqlite | plan `--json`, dry run unchanged, 6.0.14 → main (6.0.15) by file patch through the kernel's exp:upgrade, a local edit kept aside, rollback exact |
| mysql | 6.0.14 → main by file patch on MariaDB, rollback exact |
| mysql failure | a real failing kernel database step (6.0.15-review-hold, with the eng-GB language renamed) makes exp:upgrade fail; files and database are rolled back exactly |
| postgresql | 6.0.14 → main on PostgreSQL, rollback exact; a forced failure after the database step rolled back in one transaction |
| git | 6.0.14 → main by git fast-forward, `xne rollback` back to the commit, `--git-tag` rollback; local changes refuse (exit 3) |
| stable | 6.0.13 → 6.0.14 on the stable channel through the SQL path, rollback exact |

The layout under `XNE_IT_DIR`: `seeds/` (built once), `cache/` (the release store, shared), `installs/<run>/`,
`state/<run>-<name>/` (each test's backups), `secrets/` (0700: the throwaway MariaDB user's password). Installs and
databases of a run stay for inspection; remove them when you are done.

## Migrations (the integration group `LegacyTest`)

Source installs of the historical products, built without their old PHP: the release tree of the tag
(`ezsystems/ezpublish-legacy` 4.4.0, the Community Project builds 2012.9 and v2014.11.2), its database from that
tree's own `kernel_schema.sql` and `cleandata.sql` on MariaDB and PostgreSQL (the version row as the release wrote it),
settings as its setup wizard wrote them (`ezmysql`, `site` and `admin`, an `*.ini.append` file), an own extension, an
own design, a stored image and a cache file under `var/`. The hybrid is the community project skeleton (`ezpublish/`
with `ezpublish.yml` and `parameters.yml`, `web/`, `src/`) around such a tree, with no database in the legacy INI.
Exponential 6.0.0, 6.0.7 and 6.0.14 come from the release seeds.

Each case: plan `--json` (product, schema, nothing blocked, no password in the output), dry run unchanged, the
upgrade to main, then the version (tree and database row), the content counts, storage carried and caches not, the own
extension and design, the settings, the CLI bootstrap and an edit and publish of node 2 through the kernel
(`tests/integration/legacy/edit_and_publish.php` with `bin/php/ezexec.php`), and `xne rollback` with the old tree and
the database exactly as before. The hybrid project's own files are compared before and after: never written.

```bash
systemd-run --unit=xne-it-legacy --collect -p Nice=19 -p IOSchedulingClass=idle --setenv=XNE_IT_DIR=/srv/xne-test \
  --setenv=XNE_IT_PHP=/usr/bin/php --setenv=XNE_IT_RUN=lg1 --setenv=XNE_IT_ONLY=LegacyTest \
  --working-directory=<the xne package> tests/integration/run-gated.sh /srv/xne-test/log-lg1.txt
```


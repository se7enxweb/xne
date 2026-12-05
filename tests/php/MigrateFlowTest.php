<?php
declare(strict_types=1);

// The migrate method end to end through bin/xne on a fake release and a fake 4.4 install (no network): the plan,
// the dry run, the migration (stage, carry-over, settings, libraries, the chain, the kernel, health, swap) and a
// rollback that gives back the old tree and the database exactly; forced failures after every step roll back too.
// The kernel ships the historical chain for MySQL and PostgreSQL only: the fake release carries an SQLite stand-in
// so the chain's mechanics run here (the real chain runs in tests/integration/LegacyTest.php).

/** @return array{0: string, 1: string, 2: array<string,string>, 3: string} scratch, root, env, database file */
function t_migrate_world(string $name): array
{
    $s = t_scratch($name);
    $rel = $s . '/releases';
    $upgrade = <<<'PHP'
<?php
// test stand-in for exp:upgrade: like the kernel's it starts only with vendor/autoload.php (the release ships without
// vendor/, xne's composer install makes it); libraries reads composer.json, database records 6.0.15 and adds a table
if (!is_file('vendor/autoload.php')) {
    echo "An unexpected error has occurred. Please contact the webmaster.\n";
    exit(1);
}
$stages = [];
foreach ($argv as $a) {
    if (strpos($a, '--stages=') === 0) {
        $stages = explode(',', substr($a, 9));
    }
}
$ini = file_get_contents('settings/override/site.ini.append.php');
preg_match('/^Database=(.*)$/m', $ini, $m);
if (in_array('libraries', $stages, true)) {
    file_put_contents('vendor/composer-json-seen.txt', file_get_contents('composer.json'));
}
if (in_array('database', $stages, true)) {
    $pdo = new PDO('sqlite:' . trim($m[1]));
    $v = $pdo->query("SELECT value FROM ezsite_data WHERE name='ezpublish-version'")->fetchColumn();
    if ($v !== '6.0.0') {
        echo json_encode(['errors' => ["the database is at $v, 6.0.0 expected"]]), "\n";
        exit(1);
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS expaudit_event (id INTEGER PRIMARY KEY)");
    $pdo->exec("UPDATE ezsite_data SET value='6.0.15stable' WHERE name='ezpublish-version'");
}
echo json_encode(['summary' => ['applied' => count($stages)], 'stages' => []]), "\n";
exit(0);
PHP;
    // test stand-in for composer.phar: install makes vendor/autoload.php and records its arguments
    $composer = "<?php\n@mkdir('vendor', 0755, true);\nfile_put_contents('vendor/autoload.php', \"<?php // installed\\n\");\n"
        . "file_put_contents('vendor/composer-args.txt', implode(' ', array_slice(\$argv, 1)));\nfile_put_contents('vendor/composer-root-version.txt', (string) getenv('COMPOSER_ROOT_VERSION'));\nexit(0);\n__HALT_COMPILER();\n";
    \Xne\Fs::atomicWrite($s . '/bin/composer.phar', $composer);
    $status = "<?php echo json_encode(['stages' => [['stage' => 'database', 'pending' => 0], ['stage' => 'scripts', 'pending' => 0]]]), \"\\n\"; exit(0);\n";
    $console = "<?php echo \"checked\\n\"; exit(0);\n";
    $script = <<<'PHP'
<?php
// test stand-in for an update/common/scripts repair script: records that it ran (in the stage's own settings' database)
$ini = file_get_contents('settings/override/site.ini.append.php');
preg_match('/^Database=(.*)$/m', $ini, $m);
$pdo = new PDO('sqlite:' . trim($m[1]));
$pdo->exec("CREATE TABLE IF NOT EXISTS xne_script_ran (name TEXT)");
$pdo->exec("INSERT INTO xne_script_ran VALUES ('" . basename(__FILE__) . "')");
exit(getenv('XNE_TEST_SCRIPT_FAIL') === '1' ? 3 : 0);
PHP;
    t_fake_release($rel, 'v6.0.15', 'tag', '6.0.15', [
        'bin/php/upgrade.php' => $upgrade,
        'bin/php/upgradestatus.php' => $status,
        'bin/php/console' => $console,
        'composer.json' => json_encode(['name' => 'se7enxweb/exponential', 'require' => ['se7enxweb/ezwebin' => '*']]) . "\n",
        'extension/ezjscore/ezinfo.php' => "<?php // the kernel's ezjscore\n",
        'design/admin4/templates/x.tpl' => "admin4\n",
        // the SQLite stand-in of the historical chain: 4.4 -> 5.4 -> 6.0.0, with a patch-release block
        'update/database/sqlite/5.4/dbupdate-4.4.0-to-5.4.0.sql' => "UPDATE ezsite_data SET value='5.4.0alpha1' WHERE name='ezpublish-version';\n"
            . "CREATE TABLE ezpublishingqueueprocesses (ezcontentobject_version_id INTEGER);\n-- START: from 4.4.1\nCREATE TABLE ezsection_identifier_seen (id INTEGER);\n-- END: from 4.4.1\n",
        'update/database/sqlite/6.0/dbupdate-5.4.0-6.0.0.sql' => "UPDATE ezsite_data SET value='6.0.0' WHERE name='ezpublish-version';\nALTER TABLE ezuser ADD COLUMN password_hash_wide TEXT;\n",
        'update/common/scripts/4.5/updatesectionidentifier.php' => $script,
        'update/common/scripts/5.0/deduplicatecontentstategrouplanguage.php' => $script,
    ]);
    $db = $s . '/db/site.db';
    \Xne\Fs::mkdir(dirname($db));
    $pdo = new PDO('sqlite:' . $db);
    foreach (["CREATE TABLE ezsite_data (name TEXT PRIMARY KEY, value TEXT)", "INSERT INTO ezsite_data VALUES ('ezpublish-version', '4.4.0')",
        "CREATE TABLE ezcontentobject (id INTEGER PRIMARY KEY, remote_id TEXT)", "INSERT INTO ezcontentobject VALUES (1, 'a'), (4, 'b'), (57, 'c')",
        "CREATE TABLE ezcontentobject_tree (node_id INTEGER PRIMARY KEY)", "INSERT INTO ezcontentobject_tree VALUES (1), (2), (5)",
        "CREATE TABLE ezuser (contentobject_id INTEGER PRIMARY KEY, login TEXT)", "INSERT INTO ezuser VALUES (10, 'anonymous'), (14, 'admin')",
        "CREATE TABLE ezuser_setting (user_id INTEGER PRIMARY KEY)", "INSERT INTO ezuser_setting VALUES (10), (14)",
        "CREATE TABLE ezcontentclass (id INTEGER PRIMARY KEY)", "INSERT INTO ezcontentclass VALUES (1), (2)"] as $q) {
        $pdo->exec($q);
    }
    $root = $s . '/site';
    $ver = "<?php\nclass eZPublishSDK\n{\n    const VERSION_MAJOR = 4;\n    const VERSION_MINOR = 4;\n    const VERSION_RELEASE = 0;\n    const VERSION_STATE = '';\n    const VERSION_ALIAS = '4.4';\n}\n";
    foreach ([
        'lib/version.php' => $ver,
        'index.php' => "<?php // 4.4\n",
        'kernel/content/view.php' => "<?php // the 4.4 kernel\n",
        // the 5.x release's own site.ini shipped a public form token secret: never taken for the site's
        'settings/site.ini' => "[DatabaseSettings]\nDatabaseImplementation=ezmysql\n[HTMLForms]\nSecret=ThisTokenIsNotSoSecretChangeIt\n",
        'settings/override/site.ini.append.php' => "<?php /* #?ini charset=\"utf-8\"?\n[DatabaseSettings]\nDatabaseImplementation=ezsqlite3\nDatabase=$db\n"
            . "[ExtensionSettings]\nActiveExtensions[]\nActiveExtensions[]=ezjscore\nActiveExtensions[]=ezdhtml\nActiveExtensions[]=ezwebin\nActiveExtensions[]=mysite\nActiveExtensions[]=ez_network\n"
            . "[SiteAccessSettings]\nAvailableSiteAccessList[]\nAvailableSiteAccessList[]=site\n*/ ?>\n",
        'settings/override/i18n.ini.append' => "[CharacterSettings]\nCharset=utf-8\n",
        'settings/siteaccess/site/site.ini.append.php' => "<?php /*\n[SiteSettings]\nSiteName=old\n*/ ?>\n",
        'extension/mysite/ezinfo.php' => "<?php class mysiteInfo { static function info() { return array(); } }\n",
        'extension/ezdhtml/ezinfo.php' => "<?php\n",
        'extension/ezwebin/ezinfo.php' => "<?php // the site's old ezwebin\n",
        'design/oldsite/templates/pagelayout.tpl' => "old design\n",
        'design/admin/templates/x.tpl' => "the old admin design\n",
        'var/site/storage/images/logo.png' => "PNG\n",
        'var/site/cache/template/x.php' => "<?php // cache\n",
        'config.php' => "<?php // site config\n",
    ] as $p => $c) {
        \Xne\Fs::atomicWrite($root . '/' . $p, $c);
    }
    $env = ['XNE_STATE_DIR' => $s . '/state', 'XNE_CACHE_DIR' => $s . '/cache', 'XNE_SOURCES' => 'local', 'XNE_LOCAL_SOURCE' => $rel, 'XNE_CONF' => $s . '/none.conf',
        'XNE_COMPOSER' => $s . '/bin/composer.phar'];
    return [$s, $root, $env, $db];
}

/** @return array<string,mixed> */
function t_sqlite_rows(string $db, string $sql): array
{
    $pdo = new PDO('sqlite:' . $db);
    return $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
}

return [
    'plan: product ezpublish4, method migrate, the chain, extensions, settings; nothing changed' => static function (): void {
        [, $root, $env, $db] = t_migrate_world('mig-plan');
        $tree = t_tree($root);
        $dbf = md5_file($db);
        [$x, $out, $err, $j] = t_xne(['plan', '--root=' . $root, '--json'], $env);
        t_same(0, $x, $out . $err);
        $r = $j['result'];
        t_same('migrate', $r['method']);
        t_same('ezpublish4', $r['product']['id']);
        t_same('6.0.15', $r['target']['version']);
        t_same('4.4.0', $r['database']['schema']);
        t_same(['update/database/sqlite/5.4/dbupdate-4.4.0-to-5.4.0.sql', 'update/database/sqlite/6.0/dbupdate-5.4.0-6.0.0.sql'], array_values(array_map(static function ($s) {
            return $s['path'];
        }, array_filter($r['database']['chain'], static function ($s) {
            return $s['phase'] === 'A';
        }))));
        $by = array_column($r['extensions'], 'action', 'name');
        t_same(['ez_network' => 'remove', 'ezdhtml' => 'replace', 'ezjscore' => 'kernel', 'ezwebin' => 'default', 'mysite' => 'carry'], $by);
        t_true(in_array('design/oldsite', $r['carry'], true) && !in_array('design/admin', $r['carry'], true), 'own designs only: ' . json_encode($r['carry']));
        t_same([], $r['blocked']);
        [$x] = t_xne(['upgrade', '--root=' . $root, '--dry-run'], $env);
        t_same(0, $x);
        t_same($tree, t_tree($root), 'nothing written');
        t_same($dbf, md5_file($db), 'database untouched');
        t_same([], glob(dirname($root) . '/site.xne-*'), 'no stage made by a plan');
    },
    'upgrade: the new tree swapped in, old tree kept whole, settings converted; rollback exact' => static function (): void {
        [$s, $root, $env, $db] = t_migrate_world('mig-up');
        $tree = t_tree($root);
        $listing = \Xne\Client\Migrate::listing($root);
        $dbBefore = t_sqlite_rows($db, "SELECT name || '=' || value FROM ezsite_data");
        [$x, $out, $err, $j] = t_xne(['upgrade', '--root=' . $root, '--json'], $env);
        t_same(0, $x, $out . $err);
        $r = $j['result'];
        t_true($r['ok'] === true, json_encode($r));
        t_same('6.0.15', (string) \Xne\Version::fromTree($root));
        $old = $r['old_tree'];
        t_same($listing, \Xne\Client\Migrate::listing($old), 'the old tree is kept whole');
        t_true(is_file($root . '/var/site/storage/images/logo.png') && !is_file($root . '/var/site/cache/template/x.php'), 'storage carried, cache not');
        t_true(is_file($root . '/extension/mysite/ezinfo.php') && !is_dir($root . '/extension/ezdhtml') && !is_file($root . '/extension/ezwebin/ezinfo.php'), 'only the own extension carried');
        t_true(is_file($root . '/design/oldsite/templates/pagelayout.tpl') && !is_file($root . '/design/admin/templates/x.tpl'), 'own design carried, old admin design not');
        t_true(is_file($root . '/config.php') && is_file($root . '/vendor/autoload.php'), 'config.php carried, libraries installed');
        t_same('install --no-dev --no-interaction --no-progress', (string) @file_get_contents($root . '/vendor/composer-args.txt'), 'vendor/ by composer install before the kernel\'s tools');
        t_same('6.0.15', (string) @file_get_contents($root . '/vendor/composer-root-version.txt'), 'the root package is the release\'s version');
        t_true(is_file($root . '/vendor/composer-json-seen.txt'), 'then the kernel\'s libraries stage ran');
        t_true(is_file($root . '/settings/override/i18n.ini.append.php') && !is_file($root . '/settings/override/i18n.ini.append'), 'renamed');
        $ini = \Xne\Ini::load([$root . '/settings/override/site.ini.append.php']);
        t_same(['ezjscore', 'ezoe', 'ezwebin', 'mysite'], $ini->get('ExtensionSettings', 'ActiveExtensions'));
        t_true(strlen((string) $ini->get('HTMLForms', 'Secret', '')) === 64, 'a new secret');
        t_true(strpos($out, (string) $ini->get('HTMLForms', 'Secret', '')) === false, 'the secret is never printed');
        t_same('6.0.15stable', t_sqlite_rows($db, "SELECT value FROM ezsite_data WHERE name='ezpublish-version'")[0]);
        t_same(['updatesectionidentifier.php', 'deduplicatecontentstategrouplanguage.php'], t_sqlite_rows($db, 'SELECT name FROM xne_script_ran'));
        $journal = \Xne\Fs::readJson($r['backup']['dir'] . '/journal.json');
        t_true(count($journal['steps']) >= 7 && $journal['steps'][count($journal['steps']) - 1]['key'] === 'swap', 'journal: ' . json_encode(array_column($journal['steps'], 'key')));

        [$x, $out, $err] = t_xne(['rollback', '--root=' . $root, '--dry-run'], $env);
        t_same(0, $x, $out . $err);
        t_same('6.0.15', (string) \Xne\Version::fromTree($root), 'dry run changes nothing');
        [$x, $out, $err] = t_xne(['rollback', '--root=' . $root], $env);
        t_same(0, $x, $out . $err);
        t_same($tree, t_tree($root), 'the old tree back exactly');
        t_same($dbBefore, t_sqlite_rows($db, "SELECT name || '=' || value FROM ezsite_data"));
        t_same([], t_sqlite_rows($db, "SELECT name FROM sqlite_master WHERE name IN ('expaudit_event', 'ezpublishingqueueprocesses', 'xne_script_ran')"), 'the database as before');
        t_same(1, count(glob($s . '/site.xne-failed-*')), 'the migrated tree is kept aside');
    },
    'a failure after any step rolls back: old tree in place, database as before' => static function (): void {
        foreach (['stage', 'libraries', 'chain', 'kernel', 'health', 'swap'] as $step) {
            [$s, $root, $env, $db] = t_migrate_world('mig-fail-' . $step);
            $tree = t_tree($root);
            $rows = t_sqlite_rows($db, "SELECT name || '=' || value FROM ezsite_data");
            [$x, $out, $err, $j] = t_xne(['upgrade', '--root=' . $root, '--json'], $env + ['XNE_TEST_FAIL_AFTER' => $step]);
            t_same(1, $x, "$step: " . $out . $err);
            t_true($j['result']['rolled_back'] === true, "$step: " . json_encode($j['result']));
            t_same($tree, t_tree($root), "$step: the old tree in place, exact");
            t_same($rows, t_sqlite_rows($db, "SELECT name || '=' || value FROM ezsite_data"), "$step: database");
            t_same([], glob($s . '/site.xne-stage-*'), "$step: no stage left");
            t_same([], glob($s . '/site.xne-old-*'), "$step: no old tree left beside");
        }
    },
    'a failing repair script rolls back with its output in the error' => static function (): void {
        [, $root, $env, $db] = t_migrate_world('mig-script');
        $tree = t_tree($root);
        [$x, , , $j] = t_xne(['upgrade', '--root=' . $root, '--json'], $env + ['XNE_TEST_SCRIPT_FAIL' => '1']);
        t_same(1, $x);
        t_true(strpos((string) $j['result']['error'], 'updatesectionidentifier.php failed') !== false, (string) $j['result']['error']);
        t_same($tree, t_tree($root));
        t_same(['4.4.0'], t_sqlite_rows($db, "SELECT value FROM ezsite_data WHERE name='ezpublish-version'"));
    },
    'the guarded swap refuses folders xne did not make' => static function (): void {
        $s = t_scratch('mig-guard');
        \Xne\Fs::mkdir($s . '/site');
        \Xne\Fs::mkdir($s . '/site.xne-stage-1');
        \Xne\Fs::mkdir($s . '/other');
        t_throws(\Xne\XneException::class, static function () use ($s): void {
            \Xne\Client\Guard::guardedSwapIn($s . '/site', $s . '/site.xne-stage-1', $s . '/site.xne-old-1');
        }, 'a stage without the marker');
        file_put_contents($s . '/other/' . \Xne\Client\Guard::STAGE_MARKER, "x\n");
        t_throws(\Xne\XneException::class, static function () use ($s): void {
            \Xne\Client\Guard::guardedSwapIn($s . '/site', $s . '/other', $s . '/site.xne-old-1');
        }, 'a stage that is not named for the install');
        t_throws(\Xne\XneException::class, static function () use ($s): void {
            \Xne\Client\Guard::guardedSwapBack($s . '/site', $s . '/other', $s . '/site.xne-failed-1');
        }, 'an old tree that is not named for the install');
        t_throws(\Xne\XneException::class, static function () use ($s): void {
            \Xne\Client\Guard::guardedParkStage($s . '/other', $s . '/site.xne-failed-1');
        }, 'park: not a stage');
        t_true(is_dir($s . '/site') && is_dir($s . '/other') && is_dir($s . '/site.xne-stage-1'), 'nothing moved');
    },
];

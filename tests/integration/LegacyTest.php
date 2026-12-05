<?php
declare(strict_types=1);

// Migrations of the historical products to Exponential (the main branch, 6.0.15) on throwaway installs with
// throwaway databases (XNE_IT_DIR): eZ Publish 4.x, Community Project builds, 5.x legacy-only and a 5.x hybrid, on
// MariaDB and PostgreSQL; then the same check list each time (doc/legacy-upgrades.md, section 6) and a rollback that
// must give back the old tree and the database exactly.

require_once __DIR__ . '/LegacyFixture.php';

$x = static function (array $argv, string $name, array $env = []): array {
    return t_xne($argv, Fixture::env($name) + $env, Fixture::php());
};

/**
 * One migration: plan, upgrade, the checks, rollback.
 * @param array<string,mixed> $expect product, schema
 */
$migrate = static function (string $name, string $root, array $expect, array $extra = []) use ($x): void {
    $legacy = is_dir($root . '/ezpublish_legacy') ? $root . '/ezpublish_legacy' : $root;
    $into = $extra['into'] ?? $root;
    $dbRoot = $legacy;
    $drv = \Xne\Db\Factory::driver(($expect['product'] === 'ezpublish5-hybrid' ? [\Xne\Client\Hybrid::dbSettings($root)] : \Xne\Db\Factory::settings($legacy))[0]);
    $tree = LegacyFixture::tree($legacy);
    $db = $drv->fingerprint();
    $counts = $drv->counts();
    $args = ['--root=' . $root, '--channel=main'];
    if (isset($extra['into'])) {
        $args[] = '--into=' . $extra['into'];
    }
    [$c, $out, $err, $j] = $x(array_merge(['plan'], $args, ['--json']), $name);
    t_same(0, $c, 'plan: ' . substr($out, -4000) . substr($err, -2000));
    $p = $j['result'];
    t_same('migrate', $p['method']);
    t_same($expect['product'], $p['product']['id']);
    if (isset($expect['schema'])) {
        t_same($expect['schema'], $p['database']['schema']);
    }
    t_same([], $p['blocked']);
    t_true(strpos($out, (string) ($drv->describe()['password'] ?? 'no-password-field')) === false || ($drv->describe()['password'] ?? '') === '', 'no password in the plan');
    [$c, , $err] = $x(array_merge(['upgrade'], $args, ['--dry-run']), $name);
    t_same(0, $c, $err);
    t_same($tree, LegacyFixture::tree($legacy), 'dry run: files unchanged');
    t_same($db, $drv->fingerprint(), 'dry run: database unchanged');

    [$c, $out, $err, $j] = $x(array_merge(['upgrade'], $args, ['--json']), $name);
    t_same(0, $c, 'upgrade: ' . substr($out, -6000) . "\n" . substr($err, -4000));
    $r = $j['result'];
    t_same(true, $r['ok']);
    t_same('6.0.15', (string) \Xne\Version::fromTree($into));
    t_same(\Xne\Client\Product::EXPONENTIAL, \Xne\Client\Product::detect($into)['id']);
    // the checks
    $after = \Xne\Db\Factory::driver(\Xne\Db\Factory::settings($into)[0]);
    t_true(\Xne\Version::compare(\Xne\Version::base((string) $after->siteVersion()), '6.0.15') >= 0, 'version row ' . $after->siteVersion());
    $ac = $after->counts();
    foreach (['ezcontentobject', 'ezcontentobject_tree', 'ezuser', 'ezcontentclass'] as $t) {
        t_same($counts[$t], $ac[$t], "$t rows");
    }
    t_true(is_file($into . '/var/site/storage/images/xne-test/logo.png'), 'storage carried');
    t_true(!is_file($into . '/var/site/cache/template/stale.php'), 'caches never carried');
    t_true(is_file($into . '/extension/mysite/design/mysite/templates/pagelayout.tpl'), 'the own extension carried');
    t_true(is_file($into . '/design/oldsite/templates/page_head.tpl'), 'the own design carried');
    t_true(is_file($into . '/settings/override/i18n.ini.append.php') && !is_file($into . '/settings/override/i18n.ini.append'), '*.ini.append renamed');
    $ini = \Xne\Ini::load([$into . '/settings/override/site.ini.append.php']);
    t_same('ezmysqli', strtolower((string) $ini->get('DatabaseSettings', 'DatabaseImplementation', '')) === 'ezpostgresql' ? 'ezmysqli' : strtolower((string) $ini->get('DatabaseSettings', 'DatabaseImplementation', '')));
    t_true(strlen((string) $ini->get('HTMLForms', 'Secret', '')) >= 16, 'a form token secret');
    // a round trip through the kernel: an object edited and published from the CLI
    $owner = \Xne\Client\Detect::owner($into);
    putenv('XNE_PHP=' . Fixture::php());
    $k = new \Xne\Client\Kernel($into, new \Xne\Config(dirname(__DIR__, 2), [], $into), $owner);
    $k->bootstrapCheck();
    $edit = $k->run('bin/php/ezexec.php', [__DIR__ . '/legacy/edit_and_publish.php']);
    t_same(0, $edit['exit'], 'edit and publish: ' . \Xne\Client\Kernel::tail($edit));
    t_true(strpos($edit['out'], 'PUBLISHED') !== false, 'edit and publish: ' . $edit['out']);

    // rollback: the old tree and the database exactly as before
    [$c, $out, $err] = $x(['rollback', '--root=' . $root], $name);
    t_same(0, $c, 'rollback: ' . $out . $err);
    t_same($tree, LegacyFixture::tree($legacy), 'rollback: the old tree exact');
    t_same($db, $drv->fingerprint(), 'rollback: the database exact');
    if (isset($extra['into'])) {
        t_true(!file_exists($extra['into']), 'the new install moved aside');
    }
};

/** An Exponential 6.0.x install upgraded to main by file patch through the kernel's exp:upgrade, then rolled back. */
$exp6 = static function (string $tag, string $engine) use ($x): void {
    $name = 'e' . str_replace(['v', '.'], '', $tag) . substr($engine, 0, 2);
    $root = Fixture::install($name, Fixture::filesSeed($tag), $engine);
    $tree = t_tree($root);
    $db = t_db($root);
    $counts = \Xne\Db\Factory::driver(\Xne\Db\Factory::settings($root)[0])->counts();
    [$c, $out, $err, $j] = $x(['plan', '--root=' . $root, '--channel=main', '--json'], $name);
    t_same(0, $c, substr($out, -3000) . substr($err, -2000));
    t_same('exponential', $j['result']['install']['product'] ?? 'exponential');
    t_same('kernel', $j['result']['database']['mode']);
    [$c, $out, $err] = $x(['upgrade', '--root=' . $root, '--channel=main', '--json'], $name);
    t_same(0, $c, substr($out, -5000) . substr($err, -3000));
    t_same('6.0.15', (string) \Xne\Version::fromTree($root));
    $after = \Xne\Db\Factory::driver(\Xne\Db\Factory::settings($root)[0]);
    t_true(\Xne\Version::compare(\Xne\Version::base((string) $after->siteVersion()), '6.0.15') >= 0, 'version row ' . $after->siteVersion());
    foreach (['ezcontentobject', 'ezcontentobject_tree', 'ezuser'] as $t) {
        t_same($counts[$t], $after->counts()[$t], "$t rows");
    }
    putenv('XNE_PHP=' . Fixture::php());
    $k = new \Xne\Client\Kernel($root, new \Xne\Config(dirname(__DIR__, 2), [], $root), \Xne\Client\Detect::owner($root));
    $edit = $k->run('bin/php/ezexec.php', [__DIR__ . '/legacy/edit_and_publish.php']);
    t_true($edit['exit'] === 0 && strpos($edit['out'], 'PUBLISHED') !== false, 'edit and publish: ' . $edit['out'] . \Xne\Client\Kernel::tail($edit));
    [$c, $out, $err] = $x(['rollback', '--root=' . $root], $name);
    t_same(0, $c, $out . $err);
    t_same($tree, t_tree($root), 'rollback: files exact');
    t_same($db, t_db($root), 'rollback: database exact');
};

return [
    'exponential seeds: v6.0.0, v6.0.7' => static function (): void {
        Fixture::filesSeed('v6.0.0');
        Fixture::filesSeed('v6.0.7');
        Fixture::filesSeed('v6.0.14');
    },
    'exponential mysql: 6.0.0 -> main' => static function () use ($exp6): void {
        $exp6('v6.0.0', 'mysql');
    },
    'exponential postgresql: 6.0.0 -> main' => static function () use ($exp6): void {
        $exp6('v6.0.0', 'postgresql');
    },
    'exponential mysql: 6.0.7 -> main' => static function () use ($exp6): void {
        $exp6('v6.0.7', 'mysql');
    },
    'exponential postgresql: 6.0.14 -> main' => static function () use ($exp6): void {
        $exp6('v6.0.14', 'postgresql');
    },
    'legacy seeds: 4.4.0, CP 2012.9, CP 2014.11.2' => static function (): void {
        LegacyFixture::seed('4.4.0');
        LegacyFixture::seed('2012.9');
        LegacyFixture::seed('v2014.11.2');
    },
    'legacy mysql: eZ Publish 4.4.0 -> main, checks, rollback exact' => static function () use ($migrate): void {
        $root = LegacyFixture::install('ez44my', LegacyFixture::seed('4.4.0'), 'mysql');
        $migrate('ez44my', $root, ['product' => 'ezpublish4', 'schema' => '4.4.0']);
    },
    'legacy postgresql: eZ Publish 4.4.0 -> main, checks, rollback exact' => static function () use ($migrate): void {
        $root = LegacyFixture::install('ez44pg', LegacyFixture::seed('4.4.0'), 'postgresql');
        $migrate('ez44pg', $root, ['product' => 'ezpublish4', 'schema' => '4.4.0']);
    },
    'legacy mysql: Community Project 2012.9 (5.0.0alpha1) -> main' => static function () use ($migrate): void {
        $root = LegacyFixture::install('cp2012my', LegacyFixture::seed('2012.9'), 'mysql');
        $migrate('cp2012my', $root, ['product' => 'ezpublish-cp', 'schema' => '4.7.0']);
    },
    'legacy mysql: Community Project 2014.11 (5.4) legacy-only -> main' => static function () use ($migrate): void {
        $root = LegacyFixture::install('cp2014my', LegacyFixture::seed('v2014.11.2'), 'mysql');
        $migrate('cp2014my', $root, ['product' => 'ezpublish-cp', 'schema' => '5.4.0']);
    },
    'legacy postgresql: Community Project 2014.11 (5.4) legacy-only -> main' => static function () use ($migrate): void {
        $root = LegacyFixture::install('cp2014pg', LegacyFixture::seed('v2014.11.2'), 'postgresql');
        $migrate('cp2014pg', $root, ['product' => 'ezpublish-cp', 'schema' => '5.4.0']);
    },
    'legacy mysql: a 5.4 hybrid project -> a standalone install (--into), the project untouched' => static function () use ($migrate): void {
        $proj = LegacyFixture::hybrid('hyb54my', LegacyFixture::seed('v2014.11.2'), 'mysql');
        $projTree = LegacyFixture::tree($proj);
        $migrate('hyb54my', $proj, ['product' => 'ezpublish5-hybrid', 'schema' => '5.4.0'], ['into' => $proj . '-exponential']);
        t_same($projTree, LegacyFixture::tree($proj), 'the hybrid project was never written');
    },
];

<?php
declare(strict_types=1);

use Xne\Client\LegacyChain;
use Xne\XneException;

/** A target tree with the update/ file names of Exponential 6.0.15 (checked against the kernel's tree, 2026-12-04). */
function t_update_tree(string $dir): string
{
    $sql = [
        'mysql' => [
            '4.0/dbupdate-3.10.0-to-4.0.0.sql', '4.1/dbupdate-4.0.0-to-4.1.0.sql', '4.1/unstable/dbupdate-4.0.0-to-4.1.0alpha1.sql',
            '4.2/dbupdate-4.1.0-to-4.2.0.sql', '4.3/dbupdate-4.2.0-to-4.3.0.sql', '4.3/dbupdate-cluster-4.2.0-to-4.3.0.sql',
            '4.4/dbupdate-4.3.0-to-4.4.0.sql', '4.5/dbupdate-4.4.0-to-4.5.0.sql', '4.6/dbupdate-4.5.0-to-4.6.0.sql',
            '4.7/dbupdate-4.6.0-to-4.7.0.sql', '4.7/dbupdate-cluster-4.6.0-to-4.7.0.sql', '5.0/dbupdate-4.7.0-to-5.0.0.sql',
            '5.1/dbupdate-5.0.0-to-5.1.0.sql', '5.2/dbupdate-5.1.0-to-5.2.0.sql', '5.2/dbupdate-cluster-5.1.0-to-5.2.0.sql',
            '5.3/dbupdate-5.2.0-to-5.3.0.sql', '5.4/dbupdate-5.3.0-to-5.4.0.sql', '5.4/dbupdate-cluster-5.3.0-to-5.4.0.sql',
            '6.0/dbupdate-5.4.0-6.0.0.sql', '6.0/dbupdate-6.0.0-6.0.15.sql', '6.12/dbupdate-5.4.0-to-6.12.0.sql', '7.3/dbupdate-7.2.0-to-7.3.0.sql',
        ],
        'postgresql' => [
            '4.0/dbupdate-3.10.0-to-4.0.0.sql', '4.1/dbupdate-4.0.0-to-4.1.0.sql', '4.2/dbupdate-4.1.0-to-4.2.0.sql',
            '4.3/dbupdate-4.2.0-to-4.3.0.sql', '4.4/dbupdate-4.3.0-to-4.4.0.sql', '4.5/dbupdate-4.4.0-to-4.5.0.sql',
            '4.6/dbupdate-4.5.0-to-4.6.0.sql', '4.7/dbupdate-4.6.0-to-4.7.0.sql', '5.0/dbupdate-4.7.0-to-5.0.0.sql',
            '5.1/dbupdate-5.0.0-to-5.1.0.sql', '5.2/dbupdate-5.1.0-to-5.2.0.sql', '5.3/dbupdate-5.2.0-to-5.3.0.sql',
            '5.4/dbupdate-5.3.0-to-5.4.0.sql', '6.0/dbupdate-5.4-to-6.0.sql', '6.0/dbupdate-6.0.0-6.0.15.sql',
            '6.12/dbupdate-5.4.0-to-6.12.0.sql', '7.2/dbupdate-6.13.0-to-7.2.0.sql',
        ],
    ];
    foreach ($sql as $e => $files) {
        foreach ($files as $f) {
            \Xne\Fs::atomicWrite("$dir/update/database/$e/$f", "-- $f\n");
        }
    }
    foreach (LegacyChain::SCRIPTS as $s) {
        \Xne\Fs::atomicWrite("$dir/update/common/scripts/{$s[1]}", "<?php\n");
    }
    \Xne\Fs::atomicWrite("$dir/update/common/scripts/4.1/updateimagesystem.php", "<?php\n");
    return $dir;
}

/** @param list<array<string,mixed>> $steps @return list<string> */
function t_paths(array $steps, ?string $phase = null): array
{
    $out = [];
    foreach ($steps as $s) {
        if ($phase === null || $s['phase'] === $phase) {
            $out[] = $s['path'];
        }
    }
    return $out;
}

return [
    'a 4.3 MySQL site: phase A from the 4.4 file to 5.4-to-6.0.0, never 6.0.0-6.0.15, 6.12, 7.x or unstable/' => static function (): void {
        $tree = t_update_tree(t_scratch('chain'));
        $s = LegacyChain::plan($tree, 'mysql', '4.3.0');
        t_same([
            'update/database/mysql/4.4/dbupdate-4.3.0-to-4.4.0.sql', 'update/database/mysql/4.5/dbupdate-4.4.0-to-4.5.0.sql',
            'update/database/mysql/4.6/dbupdate-4.5.0-to-4.6.0.sql', 'update/database/mysql/4.7/dbupdate-4.6.0-to-4.7.0.sql',
            'update/database/mysql/5.0/dbupdate-4.7.0-to-5.0.0.sql', 'update/database/mysql/5.1/dbupdate-5.0.0-to-5.1.0.sql',
            'update/database/mysql/5.2/dbupdate-5.1.0-to-5.2.0.sql', 'update/database/mysql/5.3/dbupdate-5.2.0-to-5.3.0.sql',
            'update/database/mysql/5.4/dbupdate-5.3.0-to-5.4.0.sql', 'update/database/mysql/6.0/dbupdate-5.4.0-6.0.0.sql',
        ], t_paths($s, 'A'));
        // the expected result of the training exercise (lesson 4.2): phase B starts with 4.5's section identifier
        $b = t_paths($s, 'B');
        t_same('update/common/scripts/4.5/updatesectionidentifier.php', $b[0]);
        t_true(in_array('update/common/scripts/5.0/deduplicatecontentstategrouplanguage.php', $b, true), 'required after 5.0');
        t_true(!in_array('update/common/scripts/4.1/addlockstategroup.php', $b, true), '4.1 was passed long ago');
        t_true(!in_array('update/common/scripts/4.6/updateordernumber.php', $b, true), 'no shop orders');
        t_same([], t_paths($s, 'A0'), 'updateimagesystem only before the 4.1 file');
    },
    'PostgreSQL ends with dbupdate-5.4-to-6.0.sql' => static function (): void {
        $tree = t_update_tree(t_scratch('chain-pg'));
        $a = t_paths(LegacyChain::plan($tree, 'postgresql', '5.2.0'), 'A');
        t_same(['update/database/postgresql/5.3/dbupdate-5.2.0-to-5.3.0.sql', 'update/database/postgresql/5.4/dbupdate-5.3.0-to-5.4.0.sql',
            'update/database/postgresql/6.0/dbupdate-5.4-to-6.0.sql'], $a);
    },
    '3.10 with ezimage rows: updateimagesystem before the 4.1 file, every 4.x script, lock group once' => static function (): void {
        $tree = t_update_tree(t_scratch('chain-310'));
        $s = LegacyChain::plan($tree, 'mysql', '3.10.1', ['ezimage_rows' => 12, 'no_lock_state_group' => true, 'multilingual' => true, 'shop_orders' => 3]);
        $all = t_paths($s);
        $i41 = array_search('update/database/mysql/4.1/dbupdate-4.0.0-to-4.1.0.sql', $all, true);
        $iImg = array_search('update/common/scripts/4.1/updateimagesystem.php', $all, true);
        t_true($iImg !== false && $iImg === $i41 - 1, 'right before the 4.1 file');
        t_same('update/database/mysql/4.0/dbupdate-3.10.0-to-4.0.0.sql', $all[0]);
        $b = t_paths($s, 'B');
        foreach (['4.0/updatebinaryfile.php', '4.1/addlockstategroup.php', '4.1/fixobjectremoteid.php', '4.6/updateordernumber.php', '5.0/restorexmlrelations.php'] as $x) {
            t_true(in_array('update/common/scripts/' . $x, $b, true), $x);
        }
        t_same(1, count(array_filter($b, static function ($p) {
            return strpos($p, 'updatesectionidentifier') !== false;
        })), 'the 4.4 and 4.5 copies are the same: one runs');
        t_true(in_array('update/common/scripts/4.0/updatevatcountries.php', t_paths($s, 'B-optional'), true), 'optional ones are listed');
        foreach ($s as $st) {
            if ($st['phase'] === 'A') {
                t_true(strpos($st['path'], 'unstable') === false, 'never unstable/');
            }
        }
    },
    'DFS: the cluster files of 4.7, 5.2 and 5.4, never 4.3 (ezdbfile)' => static function (): void {
        $tree = t_update_tree(t_scratch('chain-dfs'));
        $s = LegacyChain::plan($tree, 'mysql', '4.2.0', ['dfs' => true]);
        t_same(['update/database/mysql/4.7/dbupdate-cluster-4.6.0-to-4.7.0.sql', 'update/database/mysql/5.2/dbupdate-cluster-5.1.0-to-5.2.0.sql',
            'update/database/mysql/5.4/dbupdate-cluster-5.3.0-to-5.4.0.sql'], t_paths($s, 'AC'));
        t_true(in_array('update/common/scripts/5.2/cleanupdfscache.php', t_paths($s, 'B'), true));
    },
    'a 5.4 / 2014.11 / 5.90 database: only the 6.0.0 file; 6.13.0 (eZ Platform file applied) counts as 5.4' => static function (): void {
        $tree = t_update_tree(t_scratch('chain-54'));
        foreach (['5.4.0alpha1', '5.90.0alpha1', '6.13.0'] as $sv) {
            $v = LegacyChain::schemaVersion($sv);
            t_same(['update/database/mysql/6.0/dbupdate-5.4.0-6.0.0.sql'], t_paths(LegacyChain::plan($tree, 'mysql', $v['version']), 'A'), $sv);
        }
        t_same('5.4.0', LegacyChain::schemaVersion('5.4.0alpha1')['version'], 'the 5.x files write alpha1 for a finished step');
        t_same([], LegacyChain::schemaVersion('5.4.0alpha1')['warnings']);
        t_same(1, count(LegacyChain::schemaVersion('6.13.0')['warnings']));
        t_same('4.6.0', LegacyChain::schemaVersion(null, '4.6.0')['version'], '--schema-version');
        t_throws(XneException::class, static function (): void {
            LegacyChain::schemaVersion(null);
        }, 'no version row and no override: refused');
    },
    'duplicate object remote ids: the 4.1 index waits until fixobjectremoteid.php has run' => static function (): void {
        $tree = t_update_tree(t_scratch('chain-dup'));
        $s = LegacyChain::plan($tree, 'postgresql', '4.0.0', ['dup_object_remote_ids' => 2]);
        $i = [];
        foreach ($s as $k => $st) {
            $i[$st['kind'] . ':' . basename($st['path'])] = $k;
            if ($st['kind'] === 'sql' && basename($st['path']) === 'dbupdate-4.0.0-to-4.1.0.sql') {
                t_same(LegacyChain::REMOTE_ID_INDEX, $st['omit']);
            }
        }
        t_true($i['sql-omitted:dbupdate-4.0.0-to-4.1.0.sql'] === $i['script:fixobjectremoteid.php'] + 1, 'right after the fix');
        t_true(preg_match(LegacyChain::REMOTE_ID_INDEX, 'ALTER TABLE ezcontentobject ADD UNIQUE INDEX ezcontentobject_remote_id(remote_id)') === 1);
        t_true(preg_match(LegacyChain::REMOTE_ID_INDEX, 'CREATE UNIQUE INDEX ezcontentobject_remote_id ON ezcontentobject (remote_id)') === 1);
        t_true(preg_match(LegacyChain::REMOTE_ID_INDEX, 'CREATE INDEX ezcontentobject_remote_id_other ON x (y)') === 0);
        $plain = LegacyChain::plan($tree, 'postgresql', '4.0.0');
        foreach ($plain as $st) {
            t_true(!isset($st['omit']) && $st['kind'] !== 'sql-omitted', 'nothing waits without duplicates');
        }
    },
    'a Community Project 5.0.0alpha1 database: the 4.7-to-5.0 file runs tolerant, the rest as usual' => static function (): void {
        $tree = t_update_tree(t_scratch('chain-cp'));
        $v = LegacyChain::schemaVersion('5.0.0alpha1');
        t_same('4.7.0', $v['version']);
        t_same('5.0.0', $v['tolerant_until']);
        $s = LegacyChain::plan($tree, 'mysql', $v['version'], [], $v['tolerant_until']);
        t_same('update/database/mysql/5.0/dbupdate-4.7.0-to-5.0.0.sql', $s[0]['path']);
        t_same(true, $s[0]['tolerant'] ?? false);
        t_same(false, $s[1]['tolerant'] ?? false, 'the 5.1 file is a normal step');
    },
    'SQLite and MongoDB have no historical chain' => static function (): void {
        $tree = t_update_tree(t_scratch('chain-sqlite'));
        t_throws(XneException::class, static function () use ($tree): void {
            LegacyChain::plan($tree, 'sqlite', '4.7.0');
        });
    },
    'a broken chain (a file missing) is refused, not silently shortened' => static function (): void {
        $tree = t_update_tree(t_scratch('chain-gap'));
        \Xne\Fs::atomicWrite($tree . '/update/database/mysql/5.1/dbupdate-5.0.0-to-5.1.0.sql', '');
        rename($tree . '/update/database/mysql/5.1/dbupdate-5.0.0-to-5.1.0.sql', $tree . '/update/database/mysql/5.1/README');
        t_throws(XneException::class, static function () use ($tree): void {
            LegacyChain::plan($tree, 'mysql', '4.7.0');
        });
    },
    'patch-release markers cut a file into blocks' => static function (): void {
        $seg = LegacyChain::segments("UPDATE ezsite_data SET value='4.1.0';\n\n-- START: from 4.0.1\nALTER TABLE a ADD x INT;\n-- END: from 4.0.1\n"
            . "ALTER TABLE b ADD y INT;\n-- START: from 4.6.0 using DFS cluster setup\nALTER TABLE ezdfsfile ADD z INT;\n-- END: from 4.6.0 using DFS cluster setup\n-- trailing comment\n");
        t_same([null, '4.0.1', null, '4.6.0 using DFS cluster setup'], array_map(static function ($s) {
            return $s[0];
        }, $seg));
        t_true(strpos($seg[1][1], 'ALTER TABLE a') !== false);
    },
    'the real kernel tree, when one is at hand (XNE_TEST_KERNEL_TREE)' => static function (): void {
        $tree = (string) getenv('XNE_TEST_KERNEL_TREE');
        if ($tree === '' || !is_dir($tree . '/update/database')) {
            return;
        }
        foreach (['mysql', 'postgresql'] as $e) {
            foreach (['3.10.0', '4.0.0', '4.7.0', '5.4.0'] as $from) {
                $a = t_paths(LegacyChain::plan($tree, $e, $from), 'A');
                t_true(count($a) >= 1, "$e $from");
                t_true(strpos(end($a), '/6.0/') !== false, "$e $from ends in 6.0/");
            }
            t_same(14, count(t_paths(LegacyChain::plan($tree, $e, '3.10.0'), 'A')), "$e: 14 files from 3.10 to 6.0.0 (table 14.5.5, rows 1-14)");
        }
    },
    'an object already in place is recorded on both engines alike: the unknown column too (Community Project 2012.9)' => static function (): void {
        foreach ([[1054, 42703], [1060, 42701], [1091, 42704]] as [$my, $pg]) {
            t_true(in_array($my, LegacyChain::ALREADY['mysql'], true), "mysql $my");
            t_true(in_array((string) $pg, LegacyChain::ALREADY['postgresql'], true), "postgresql $pg");
        }
    },
];

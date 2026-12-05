<?php
declare(strict_types=1);

namespace Xne\Client;

use Xne\Db\Driver;
use Xne\Version;
use Xne\XneException;

/**
 * LegacyChain: the database steps from a historical schema (3.10, 4.x, 5.x) to the 6.0.0 schema, read from the target
 * release's own update/ tree, in the order the kernel documentation sets (doc/eng-us/install/14-migrating-from-4x.md,
 * 14.5; 15-migrating-from-5x-legacy.md, 15.7). The kernel's exp:upgrade takes the database from 6.0.0 to the target.
 *
 *  A0  update/common/scripts/4.1/updateimagesystem.php, before the 4.1 file, only when ezimage has rows
 *  A   every update/database/<engine>/<x.y>/dbupdate-*.sql from the schema version to 6.0.0, whole and in order;
 *      blocks "-- START: from X" ... "-- END: from X" hold what a patch release already shipped: their statements may
 *      find their object in place (a duplicate column, key or table is then recorded, not an error)
 *  AC  the DFS cluster files (4.7: only the ezdfsfile block; 5.2; 5.4) against the cluster database
 *  B   the repair scripts of every line passed, in version order, against the finished schema (table 14.5.6)
 */
final class LegacyChain
{
    /** The schema the chain ends at; the kernel's exp:upgrade goes on from there. */
    public const END = '6.0.0';

    /**
     * The repair scripts (phase B), in order: line (passed when the schema was below <line>.0), script, arguments,
     * when (a fact name, or '' for always), mode (run, report: run in its dry-run / listing mode and report, optional:
     * listed, never run). Source: table 14.5.6 and 15.7 step 7 of the kernel documentation.
     */
    public const SCRIPTS = [
        ['4.0', '4.0/updatebinaryfile.php', [], '', 'run'],
        ['4.0', '4.0/updatevatcountries.php', [], '', 'optional'],
        ['4.0', '4.0/updatetipafriendpolicy.php', [], '', 'optional'],
        ['4.1', '4.1/addlockstategroup.php', [], 'no_lock_state_group', 'run'],
        ['4.1', '4.1/fixclassremoteid.php', ['--mode=a'], '', 'run'],
        ['4.1', '4.1/fixnoderemoteid.php', ['--mode=a'], '', 'run'],
        ['4.1', '4.1/fixobjectremoteid.php', ['--mode=a'], '', 'run'],
        ['4.1', '4.1/fixezurlobjectlinks.php', ['--fix'], '', 'run'],
        ['4.1', '4.1/initurlaliasmlid.php', [], '', 'run'],
        ['4.1', '4.1/correctxmlalign.php', [], '', 'run'],
        ['4.2', '4.2/fixorphanimages.php', ['-n'], '', 'run'],
        ['4.3', '4.3/updatenodeassignment.php', [], '', 'run'],
        ['4.5', '4.5/updatesectionidentifier.php', [], '', 'run'],
        ['4.6', '4.6/removetrashedimages.php', [], '', 'optional'],
        ['4.6', '4.6/updateordernumber.php', [], 'shop_orders', 'run'],
        ['5.0', '5.0/deduplicatecontentstategrouplanguage.php', [], '', 'run'],
        ['5.0', '5.0/restorexmlrelations.php', [], 'multilingual', 'run'],
        ['5.0', '5.0/disablesuspicioususers.php', [], '', 'report'],
        ['5.1', '5.1/fiximagesoutsidevardir.php', ['--dry-run'], '', 'report'],
        ['5.2', '5.2/cleanupdfscache.php', [], 'dfs', 'run'],
        ['5.3', '5.3/recreateimagesreferences.php', ['--dry-run'], '', 'report'],
        ['5.3', '5.3/updatenodeassignmentparentremoteids.php', ['-n'], '', 'run'],
        ['5.4', '5.4/cleanuntranslatablerelations.php', ['--dry-run'], '', 'report'],
        ['5.4', '5.4/cleanupfieldvaluerelations.php', ['-n'], '', 'run'],
        ['5.4', '5.4/fixremovedezurlobjectlinks.php', ['--fix'], '', 'run'],
        ['5.4', '5.4/fixtrashedimagereferences.php', ['--dry-run'], '', 'report'],
        ['6.0', 'updatenbxmlcontents.php', ['--dry-run', '-n'], '', 'report'],
    ];

    /** The 4.1 statement that waits for unique object remote ids (MySQL and PostgreSQL spelling). */
    public const REMOTE_ID_INDEX = '/^(ALTER\s+TABLE\s+ezcontentobject\s+ADD\s+UNIQUE\s+INDEX|CREATE\s+UNIQUE\s+INDEX)\s+ezcontentobject_remote_id\b/i';

    /**
     * Errors a statement inside a patch-release block (or a pre-release's file) may meet when the site already has its
     * object. An unknown column (MySQL 1054, PostgreSQL 42703) is a statement that reads a column the change already
     * replaced: Community Project 2012.9 has ezgeneral_digest_user_settings.user_id and no address column, so the
     * 5.0 file's DELETE ... WHERE address NOT IN ... found no address.
     */
    public const ALREADY = [
        'mysql' => [1050, 1054, 1060, 1061, 1062, 1068, 1091, 1826],
        'postgresql' => ['42P07', '42701', '42710', '23505', '42P16', '42704', '42703'],
    ];

    /**
     * The schema version the chain starts from: the database's ezsite_data row without its pre-release state (the 5.x
     * update files write 5.1.0alpha1 .. 5.4.0alpha1 for a finished step). An eZ Platform 6.13.0 row (its 5.4-to-6.13
     * file was applied) counts as 5.4.0. @return array{version: string, warnings: list<string>}
     */
    public static function schemaVersion(?string $siteVersion, ?string $override = null): array
    {
        $w = [];
        $v = $override !== null && $override !== '' ? $override : (string) $siteVersion;
        if (!Version::valid($v)) {
            throw XneException::refused('the database has no readable version row (ezsite_data ezpublish-version: ' . var_export($siteVersion, true)
                . '): name the schema with --schema-version=<x.y.z> after checking it (doc/legacy-guide.md, "Which version is the database")');
        }
        $p = Version::parse($v);
        $base = Version::base($v);
        $tolerant = null;
        if ($p !== null && $p['state'] !== 'stable' && !preg_match('/^5\.[1-4]\.0$/', $base)) {
            // a pre-release (a Community Project build: 2011.9 to 2013.01 record 5.0.0alpha1) has part of its line's
            // changes: the file into that line runs from the line before, and a statement whose object is in
            // place already is recorded, not an error
            $prev = self::previousLine($base);
            if ($prev !== null) {
                $w[] = "the database records the pre-release $v (a Community Project build or a pre-release): the file into " . Version::line($base) . " runs from $prev, and what is in place already is recorded";
                $tolerant = $base;
                $base = $prev;
            } else {
                $w[] = "the database records the pre-release $v; xne treats it as $base";
            }
        }
        if (Version::compare($base, '6.0.0') >= 0 && Version::compare($base, '6.13.0') >= 0 && Version::compare($base, '7.0.0') < 0) {
            $w[] = "the database records $v: the eZ Platform 5.4-to-6.13 update was applied; its changes do not stop Exponential, and the chain goes on from 5.4.0 (chapter 15.3)";
            $base = '5.4.0';
        }
        return ['version' => $base, 'warnings' => $w, 'tolerant_until' => $tolerant];
    }

    /** "5.0.0" -> "4.7.0", "4.0.0" -> "3.10.0": the start of the stable file into $v's line. */
    private static function previousLine(string $v): ?string
    {
        $map = ['4.0.0' => '3.10.0', '4.1.0' => '4.0.0', '4.2.0' => '4.1.0', '4.3.0' => '4.2.0', '4.4.0' => '4.3.0', '4.5.0' => '4.4.0',
            '4.6.0' => '4.5.0', '4.7.0' => '4.6.0', '5.0.0' => '4.7.0', '6.0.0' => '5.4.0'];
        return $map[$v] ?? null;
    }

    /**
     * The ordered steps. $facts: ezimage_rows, multilingual, shop_orders, dfs, no_lock_state_group (bool/int each).
     * @param array<string,mixed> $facts
     * @return list<array<string,mixed>>
     */
    public static function plan(string $tree, string $engine, string $from, array $facts = [], ?string $tolerantUntil = null): array
    {
        $older = array_filter(self::files($tree, $engine), static function ($f) {
            return Version::compare($f[1], self::END) <= 0;
        });
        if ($older === []) {
            // the kernel ships the historical chain for MySQL and PostgreSQL only
            throw XneException::refused("there is no historical update chain for $engine: SQLite support begins with 6.0.1 and MongoDB with 6.0.14; migrate the site on MySQL or PostgreSQL first, then switch engines (chapter 9.9)");
        }
        $steps = [];
        $passed = [];
        $cur = $from;
        foreach (self::files($tree, $engine) as [$a, $b, $rel]) {
            if (Version::compare($b, self::END) > 0) {
                continue;
            }
            if (Version::compare($a, $cur) <= 0 && Version::compare($b, $cur) > 0) {
                $line = Version::line($b);
                if ($line === '4.1' && !empty($facts['ezimage_rows'])) {
                    $steps[] = self::script('A0', '4.1/updateimagesystem.php', [], 'converts ezimage attributes (ezimage has ' . (int) $facts['ezimage_rows'] . ' row(s)) before the 4.1 file drops that table');
                }
                $st = ['phase' => 'A', 'kind' => 'sql', 'path' => $rel, 'from' => $a, 'to' => $b];
                if ($tolerantUntil !== null && Version::compare($b, $tolerantUntil) <= 0) {
                    $st['tolerant'] = true;
                }
                if ($line === '4.1' && !empty($facts['dup_object_remote_ids'])) {
                    // 14.5.3: the unique index waits until fixobjectremoteid.php --mode=a has made the ids unique
                    $st['omit'] = self::REMOTE_ID_INDEX;
                }
                $steps[] = $st;
                $cl = self::clusterFile($tree, $engine, $line);
                if ($cl !== null && !empty($facts['dfs'])) {
                    $steps[] = ['phase' => 'AC', 'kind' => 'cluster-sql', 'path' => $cl, 'from' => $a, 'to' => $b, 'blocks' => 'dfs'];
                }
                $passed[] = $line;
                $cur = $b;
            }
        }
        if (Version::compare($cur, self::END) < 0) {
            throw XneException::refused("the update chain of $engine stops at $cur: the target's update/database/$engine has no file from there to " . self::END);
        }
        foreach (self::SCRIPTS as [$line, $script, $args, $when, $mode]) {
            // a line is passed when the schema started below it (the 6.0 entry: always, it reads the whole site)
            if ($line !== '6.0' && Version::compare($from, $line . '.0') >= 0) {
                continue;
            }
            if (!is_file($tree . '/update/common/scripts/' . $script)) {
                continue;
            }
            if ($when !== '' && empty($facts[$when])) {
                continue;
            }
            $steps[] = self::script($mode === 'run' ? 'B' : ($mode === 'report' ? 'B-report' : 'B-optional'), $script, $args, '', $mode);
            if ($script === '4.1/fixobjectremoteid.php' && !empty($facts['dup_object_remote_ids'])) {
                foreach ($steps as $st) {
                    if (isset($st['omit'])) {
                        $steps[] = ['phase' => 'B', 'kind' => 'sql-omitted', 'path' => $st['path'], 'omit' => $st['omit'],
                            'why' => 'the unique index on ezcontentobject.remote_id, now that the ids are unique'];
                    }
                }
            }
        }
        return $steps;
    }

    /** @return array<string,mixed> */
    private static function script(string $phase, string $script, array $args, string $why, string $mode = 'run'): array
    {
        return ['phase' => $phase, 'kind' => 'script', 'path' => 'update/common/scripts/' . $script, 'args' => $args, 'mode' => $mode, 'why' => $why];
    }

    /**
     * The chain files of an engine: [from, to, relative path], sorted by target then start; unstable/ never.
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function files(string $tree, string $engine): array
    {
        $out = [];
        foreach ((array) @glob($tree . '/update/database/' . $engine . '/*/dbupdate-*.sql') as $f) {
            $f = (string) $f;
            if (strpos(basename($f), 'cluster') !== false
                || !preg_match('/dbupdate-([\d.]+\w*?)-(?:to-)?([\d.]+\w*)\.sql$/', basename($f), $m)) {
                continue;
            }
            $a = self::fileVersion($m[1]);
            $b = self::fileVersion($m[2]);
            if (Version::valid($a) && Version::valid($b)) {
                $out[] = [$a, $b, substr($f, strlen($tree) + 1)];
            }
        }
        usort($out, static function ($x, $y) {
            return Version::compare($x[1], $y[1]) ?: Version::compare($x[0], $y[0]);
        });
        return $out;
    }

    /** "5.4" in dbupdate-5.4-to-6.0.sql means 5.4.0. */
    private static function fileVersion(string $v): string
    {
        return preg_match('/^\d+\.\d+$/', $v) ? $v . '.0' : $v;
    }

    private static function clusterFile(string $tree, string $engine, string $line): ?string
    {
        foreach ((array) @glob($tree . '/update/database/' . $engine . '/' . $line . '/dbupdate-cluster-*.sql') as $f) {
            // 4.3 only touches ezdbfile, the removed database cluster
            if ($line !== '4.3') {
                return substr((string) $f, strlen($tree) + 1);
            }
        }
        return null;
    }

    /**
     * A file cut into segments by its patch-release markers: [block or null, text]. "-- START: from 4.0.1" opens a
     * block named "4.0.1"; "-- START: from 4.6.0 using DFS cluster setup" one named "4.6.0 using DFS cluster setup".
     * @return list<array{0: ?string, 1: string}>
     */
    public static function segments(string $text): array
    {
        $out = [];
        $buf = '';
        $block = null;
        foreach (preg_split('/(?<=\n)/', $text) as $line) {
            if (preg_match('/^--\s*START:\s*from\s+(.+?)\s*$/i', $line, $m)) {
                $out[] = [$block, $buf];
                $buf = '';
                $block = $m[1];
                continue;
            }
            if (preg_match('/^--\s*END:\s*from\s+(.+?)\s*$/i', $line)) {
                $out[] = [$block, $buf];
                $buf = '';
                $block = null;
                continue;
            }
            $buf .= $line;
        }
        $out[] = [$block, $buf];
        return array_values(array_filter($out, static function ($s) {
            return trim(preg_replace('/^\s*--.*$/m', '', $s[1])) !== '';
        }));
    }

    /**
     * Runs one chain file. Statements outside blocks must succeed; a statement inside a patch-release block that meets
     * its object already in place (ALREADY) is recorded as such. $only: for a cluster file, the block names to run
     * ("dfs": blocks naming DFS, or no block); every other block is left out.
     * $omit: a pattern of statements left out (run later with $onlyOmitted, which runs only those).
     * @return array{statements: int, already: list<string>, skipped_blocks: list<string>, omitted: list<string>}
     */
    public static function runFile(Driver $db, string $file, string $only = '', string $omit = '', bool $onlyOmitted = false, bool $tolerant = false): array
    {
        $engine = $db->engine();
        $res = ['statements' => 0, 'already' => [], 'skipped_blocks' => [], 'omitted' => []];
        $pg = $engine === 'postgresql';
        if ($pg) {
            // one transaction per file on PostgreSQL (DDL is transactional there): a failure leaves no half file
            $db->pdo()->beginTransaction();
        }
        try {
            self::runSegments($db, $file, $only, $res, $omit, $onlyOmitted, $tolerant);
        } catch (\Throwable $e) {
            if ($pg && $db->pdo()->inTransaction()) {
                $db->pdo()->rollBack();
            }
            throw $e;
        }
        if ($pg) {
            $db->pdo()->commit();
        }
        return $res;
    }

    /** @param array{statements: int, already: list<string>, skipped_blocks: list<string>} $res */
    private static function runSegments(Driver $db, string $file, string $only, array &$res, string $omit, bool $onlyOmitted, bool $tolerant): void
    {
        $engine = $db->engine();
        foreach (self::segments((string) file_get_contents($file)) as [$block, $text]) {
            if ($tolerant && $block === null) {
                $block = 'pre-release';
            }
            if ($only === 'dfs' && $block !== null && stripos($block, 'DFS') === false) {
                $res['skipped_blocks'][] = $block;
                continue;
            }
            foreach (Driver::splitSql($text, $engine === 'mysql') as $sql) {
                $omitted = $omit !== '' && preg_match($omit, $sql) === 1;
                if ($omitted !== $onlyOmitted) {
                    if ($omitted) {
                        $res['omitted'][] = self::shortSql($sql);
                    }
                    continue;
                }
                $res['statements']++;
                try {
                    if ($engine === 'postgresql' && $block !== null) {
                        // a failed statement aborts a PostgreSQL transaction: each block statement in its own savepoint
                        $db->pdo()->exec('SAVEPOINT xne_stmt');
                    }
                    $db->pdo()->exec($sql);
                    if ($engine === 'postgresql' && $block !== null) {
                        $db->pdo()->exec('RELEASE SAVEPOINT xne_stmt');
                    }
                } catch (\PDOException $e) {
                    $code = $engine === 'mysql' ? (int) ($e->errorInfo[1] ?? 0) : (string) ($e->errorInfo[0] ?? $e->getCode());
                    if ($block !== null && in_array($code, self::ALREADY[$engine] ?? [], true)) {
                        if ($engine === 'postgresql') {
                            $db->pdo()->exec('ROLLBACK TO SAVEPOINT xne_stmt');
                        }
                        $res['already'][] = 'from ' . $block . ': ' . self::shortSql($sql) . ' (' . $code . ')';
                        continue;
                    }
                    throw new XneException(basename($file) . ': statement ' . $res['statements'] . ' failed: ' . preg_replace('/\s+/', ' ', $e->getMessage())
                        . ' [' . self::shortSql($sql) . ']');
                }
            }
        }
    }

    private static function shortSql(string $sql): string
    {
        $s = preg_replace('/\s+/', ' ', trim($sql));
        return strlen($s) > 120 ? substr($s, 0, 117) . '...' : $s;
    }
}

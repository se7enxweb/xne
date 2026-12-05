<?php
declare(strict_types=1);

namespace Xne\Client;

use Xne\Db\Driver;
use Xne\Ini;

/**
 * LegacyPreflight: the read-only checks of a historical database before its chain runs (kernel documentation 14.5.2,
 * 14.5.3, 15.3, 15.7): the facts the chain's conditional steps need, and the traps (data the old chain fails on,
 * charset and table type, PostgreSQL's encoding and pgcrypto). Nothing is written.
 */
final class LegacyPreflight
{
    /**
     * @return array{facts: array<string,mixed>, traps: list<array{id: string, level: string, message: string, fix: string}>, charset: array<string,mixed>}
     */
    public static function run(Driver $db, string $legacyRoot, string $schema): array
    {
        $engine = $db->engine();
        $tables = array_flip(array_map('strtolower', $db->tables()));
        $has = static function (string $t) use ($tables): bool {
            return isset($tables[$t]);
        };
        $one = static function (string $sql) use ($db) {
            try {
                $r = $db->pdo()->query($sql);
                return $r === false ? null : $r->fetchColumn();
            } catch (\PDOException $e) {
                return null;
            }
        };
        $count = static function (string $sql) use ($one): int {
            return (int) $one('SELECT COUNT(*) FROM (' . $sql . ') xne_c');
        };
        $traps = [];
        $trap = static function (string $id, string $level, string $message, string $fix) use (&$traps): void {
            $traps[] = ['id' => $id, 'level' => $level, 'message' => $message, 'fix' => $fix];
        };
        $below = static function (string $v) use ($schema): bool {
            return \Xne\Version::compare($schema, $v) < 0;
        };

        $f = [];
        $f['ezimage_rows'] = $has('ezimage') ? (int) $one('SELECT COUNT(*) FROM ezimage') : 0;
        $f['multilingual'] = $has('ezcontent_language') && (int) $one('SELECT COUNT(*) FROM ezcontent_language') > 1;
        $f['shop_orders'] = $has('ezorder') ? (int) $one('SELECT COUNT(*) FROM ezorder WHERE is_temporary = 0') : 0;
        $f['no_lock_state_group'] = !$has('ezcobj_state_group') || (int) $one("SELECT COUNT(*) FROM ezcobj_state_group WHERE identifier = 'ez_lock'") === 0;
        $file = Ini::load(array_merge([$legacyRoot . '/settings/file.ini'], Ini::candidates($legacyRoot . '/settings/override', 'file.ini')));
        $handler = strtolower((string) $file->get('ClusteringSettings', 'FileHandler', ''));
        $f['dfs'] = strpos($handler, 'dfs') !== false;
        $f['db_cluster'] = in_array($handler, ['ezdbfilehandler', 'ezfs2filehandler'], true);
        $f['counts'] = [];
        foreach (['ezcontentobject', 'ezcontentobject_tree', 'ezuser', 'ezurlalias_ml', 'ezimagefile', 'ezcontentobject_attribute'] as $t) {
            if ($has($t)) {
                $f['counts'][$t] = (int) $one('SELECT COUNT(*) FROM ' . $t);
            }
        }
        if ($f['db_cluster']) {
            $trap('legacy-db-cluster', 'block', 'the site uses ' . $handler . ', the database cluster handler, which Exponential removed (EZP-20288)',
                'move the files back to the file system on the old site first (php bin/php/clusterize.php -u), then plan again (chapter 14.4)');
        }

        // 14.5.3: three statements of the old chain fail on data older releases allowed
        if ($has('ezcontentobject') && $below('4.1.0')) {
            $n = $count('SELECT remote_id FROM ezcontentobject WHERE remote_id IS NOT NULL GROUP BY remote_id HAVING COUNT(*) > 1');
            $f['dup_object_remote_ids'] = $n;
            if ($n > 0) {
                $trap('legacy-duplicate-remote-ids', 'warn', "$n object remote id(s) are used more than once: the 4.1 file's unique index would fail",
                    'xne runs the 4.1 file without that index, then fixobjectremoteid.php --mode=a, then adds the index (14.5.3)');
            }
        }
        if ($has('ezgeneral_digest_user_settings') && $below('5.0.0')) {
            $n = $count('SELECT address FROM ezgeneral_digest_user_settings GROUP BY address HAVING COUNT(*) > 1');
            $f['dup_digest_addresses'] = $n;
            if ($n > 0 && $below('4.1.0')) {
                $trap('legacy-duplicate-digest-addresses', 'block', "$n digest address(es) are listed more than once: the 4.1 file's unique index would fail",
                    'keep the oldest row of each address before the chain (the DELETE of 14.5.3 for your engine), on the old site, then plan again');
            }
        }
        if ($has('ezuser') && $has('ezuser_setting')) {
            $n = (int) $one('SELECT COUNT(*) FROM ezuser u LEFT JOIN ezuser_setting s ON s.user_id = u.contentobject_id WHERE s.user_id IS NULL');
            $f['users_without_setting'] = $n;
            if ($n > 0) {
                $trap('legacy-users-without-settings', 'info', "$n account(s) have no ezuser_setting row; 6.0.15 refuses them at sign-in",
                    'the kernel step creates the missing rows (createmissingusersettings) during the upgrade');
            }
        }
        if (!$has('ezcontentobject') || !$has('ezsite_data')) {
            $trap('legacy-not-a-site-database', 'block', 'the database has no ' . (!$has('ezsite_data') ? 'ezsite_data' : 'ezcontentobject') . ' table: it is not the site\'s database',
                'check [DatabaseSettings] of settings/override/site.ini.append.php (in a hybrid project: parameters.yml / ezpublish.yml)');
        }
        if ($has('ezcontentobject_attribute') && (int) $one("SELECT COUNT(*) FROM ezcontentobject_attribute WHERE data_type_string = 'ezrichtext'") > 0) {
            $trap('legacy-ezrichtext', 'block', 'content uses the ezrichtext field type, which only the Symfony side of 5.x / eZ Platform had',
                'convert those fields to ezxmltext on the old site, or remove them, before the migration (chapter 15.8)');
        }

        // 14.5.2: charset and table type
        $cs = ['engine' => $engine];
        $i18n = Ini::load(array_merge([$legacyRoot . '/settings/i18n.ini'], Ini::candidates($legacyRoot . '/settings/override', 'i18n.ini')));
        $cs['site_charset'] = strtolower((string) $i18n->get('CharacterSettings', 'Charset', 'utf-8'));
        if ($engine === 'mysql') {
            $rows = [];
            try {
                $q = $db->pdo()->query('SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\'');
                $rows = $q === false ? [] : $q->fetchAll(\PDO::FETCH_NUM);
            } catch (\PDOException $e) {
            }
            $cs['not_innodb'] = [];
            $cs['by_charset'] = [];
            foreach ($rows as [$t, $eng, $coll]) {
                if (strcasecmp((string) $eng, 'InnoDB') !== 0) {
                    $cs['not_innodb'][] = $t;
                }
                $c = strtolower(explode('_', (string) $coll)[0]);
                $cs['by_charset'][$c] = ($cs['by_charset'][$c] ?? 0) + 1;
            }
            $cs['database_default'] = (string) $one('SELECT @@character_set_database');
            $nonUtf = array_diff_key($cs['by_charset'], ['utf8' => 1, 'utf8mb3' => 1, 'utf8mb4' => 1]);
            $cs['non_utf8_tables'] = array_sum($nonUtf);
            if ($cs['not_innodb'] !== []) {
                $trap('legacy-myisam', 'info', count($cs['not_innodb']) . ' table(s) are not InnoDB', 'xne converts them first (ezconvertmysqltabletype.php --newtype=InnoDB, 14.5.2)');
            }
            if ($cs['non_utf8_tables'] > 0 && !in_array($cs['site_charset'], ['utf-8', 'utf8'], true)) {
                $trap('legacy-charset', 'info', $cs['non_utf8_tables'] . ' table(s) are in ' . implode(', ', array_keys($nonUtf)) . ' and the site\'s charset is ' . $cs['site_charset'],
                    'xne converts the database with the kernel\'s ezconvertdbcharset.php (XML and serialized data included) and sets the site to utf-8 (14.5.2)');
            } elseif ($cs['non_utf8_tables'] > 0) {
                $trap('legacy-charset-mixed', 'block', $cs['non_utf8_tables'] . ' table(s) are in ' . implode(', ', array_keys($nonUtf)) . ' while the site\'s charset is utf-8: how the bytes were stored cannot be told from the settings',
                    'check a page with non-ASCII text on the old site; convert on a copy with ezconvertdbcharset.php (or by a binary round trip if the columns hold UTF-8 bytes) and plan again');
            }
        } elseif ($engine === 'postgresql') {
            $cs['server_encoding'] = (string) $one('SHOW server_encoding');
            $cs['pgcrypto'] = (bool) $one("SELECT COUNT(*) FROM pg_available_extensions WHERE name = 'pgcrypto'");
            if (strtoupper($cs['server_encoding']) !== 'UTF8') {
                $trap('legacy-pg-encoding', 'block', 'the database encoding is ' . $cs['server_encoding'] . ', not UTF8',
                    'dump and restore into a new UTF8 database, or convert with ezconvertdbcharset.php on a copy (14.5.2), then plan again');
            }
            if (!$cs['pgcrypto']) {
                $trap('legacy-pg-pgcrypto', 'block', 'the PostgreSQL server does not offer the pgcrypto extension (function digest), which 6.0 needs',
                    'install the server\'s contrib package (postgresql-contrib) and plan again (chapter 9.4)');
            }
        }
        return ['facts' => $f, 'traps' => $traps, 'charset' => $cs];
    }
}

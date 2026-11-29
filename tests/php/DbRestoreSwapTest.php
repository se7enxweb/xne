<?php
declare(strict_types=1);

// The restore by swap (0.3.0.23): a rollback loads the dump into fresh tables beside the live ones (a fresh database
// or prefixed tables on MySQL/MariaDB, a fresh schema on PostgreSQL) and swaps them in at once, so the site keeps its
// old tables while a long restore loads; a load that fails leaves the live tables untouched; nothing of the fresh or
// the old tables is left behind. The parts without a server always run; the rest needs a real server, named as for
// DbStreamTest (the database must exist and its name start with xne_test_; it is emptied):
//   XNE_TEST_PGSQL='{"server":"/tmp","port":"5432","user":"root","password":"","database":"xne_test_stream"}'
//   XNE_TEST_MYSQL='{"server":"127.0.0.1","port":"3306","user":"root","password":"...","database":"xne_test_stream"}'

use Xne\Db\Mysql;
use Xne\Db\Pgsql;

$tests = [
    'MySQL: the fresh names fit 64 characters, a view statement is told from a table named view, statements get their prefix' => static function (): void {
        $db = Mysql::freshDatabaseName(str_repeat('d', 70), 'abc123');
        t_same(64, strlen($db));
        t_same('_xne_abc123', substr($db, -11));
        t_same('site_xne_abc123', Mysql::freshDatabaseName('site', 'abc123'));
        t_true(Mysql::isViewStatement('CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `v` AS select 1'));
        t_true(Mysql::isViewStatement('CREATE VIEW `v` AS select 1'));
        t_true(!Mysql::isViewStatement("CREATE TABLE `view` (\n  `id` int\n)"));
        t_true(!Mysql::isViewStatement('INSERT INTO `v` VALUES (1)'));
        t_same("CREATE TABLE `xnr_abc123_ezx` (\n  `id` int\n)", Mysql::prefixStatement("CREATE TABLE `ezx` (\n  `id` int\n)", 'abc123'));
        t_same("INSERT INTO `xnr_abc123_a``b` VALUES ('INSERT INTO `c`')", Mysql::prefixStatement("INSERT INTO `a``b` VALUES ('INSERT INTO `c`')", 'abc123'));
        t_same('SET FOREIGN_KEY_CHECKS=0', Mysql::prefixStatement('SET FOREIGN_KEY_CHECKS=0', 'abc123'));
    },
    'PostgreSQL: only the index definitions are pointed at the fresh schema' => static function (): void {
        t_same('CREATE UNIQUE INDEX i ON "xne_restore_1".t USING btree (a)', Pgsql::intoSchema('CREATE UNIQUE INDEX i ON public.t USING btree (a)', 'public', '"xne_restore_1"'));
        t_same('CREATE INDEX i ON ONLY "xne_restore_1".t USING btree (a)', Pgsql::intoSchema('CREATE INDEX i ON ONLY public.t USING btree (a)', 'public', '"xne_restore_1"'));
        t_same('CREATE TABLE "t" (a int)', Pgsql::intoSchema('CREATE TABLE "t" (a int)', 'public', '"xne_restore_1"'));
        t_same("INSERT INTO \"t\" (a) VALUES ('ON public.x')", Pgsql::intoSchema("INSERT INTO \"t\" (a) VALUES ('ON public.x')", 'public', '"x"'));
    },
];

$engines = ['postgresql' => ['XNE_TEST_PGSQL', 'ezpostgresql'], 'mysql' => ['XNE_TEST_MYSQL', 'ezmysqli']];
foreach ($engines as $engine => [$var, $impl]) {
    $json = getenv($var);
    if ($json === false || $json === '') {
        continue;
    }
    $pg = $engine === 'postgresql';
    $settings = static function () use ($json, $var, $engine, $impl): array {
        $s = json_decode((string) $json, true);
        t_true(is_array($s), "$var is not a JSON object");
        t_true(strncmp((string) ($s['database'] ?? ''), 'xne_test_', 9) === 0, "$var: the database name must start with xne_test_ (it is emptied)");
        return $s + ['engine' => $engine, 'implementation' => $impl];
    };
    // the database emptied, then the site's tables: two with rows, one with a sequence/auto increment, a view
    $empty = static function (\Xne\Db\Driver $d) use ($pg): void {
        $pdo = $d->pdo();
        foreach ($pg ? ['v', 'm'] : [] as $k) {
            foreach ($pdo->query("SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND c.relkind = '$k'")->fetchAll(\PDO::FETCH_COLUMN) as $v) {
                $pdo->exec(($k === 'm' ? 'DROP MATERIALIZED VIEW ' : 'DROP VIEW ') . $d->quoteIdent((string) $v) . ' CASCADE');
            }
        }
        if (!$pg) {
            foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'")->fetchAll(\PDO::FETCH_NUM) as $r) {
                $pdo->exec('DROP VIEW ' . $d->quoteIdent((string) $r[0]));
            }
        }
        foreach ($d->tables() as $t) {
            $pdo->exec('DROP TABLE ' . $d->quoteIdent($t) . ($pg ? ' CASCADE' : ''));
        }
    };
    $setup = static function (array $s) use ($pg, $empty): \Xne\Db\Driver {
        $d = \Xne\Db\Factory::driver($s);
        $empty($d);
        $pdo = $d->pdo();
        if ($pg) {
            $pdo->exec('CREATE SEQUENCE node_s');
            $pdo->exec("CREATE TABLE node (id integer DEFAULT nextval('node_s') NOT NULL PRIMARY KEY, name varchar(50) NOT NULL)");
            $pdo->exec('ALTER SEQUENCE node_s OWNED BY node.id');
            $pdo->exec('CREATE INDEX node_name ON node (name)');
        } else {
            $pdo->exec('CREATE TABLE node (id int NOT NULL AUTO_INCREMENT PRIMARY KEY, name varchar(50) NOT NULL, KEY node_name (name)) ENGINE=InnoDB');
        }
        $pdo->exec("INSERT INTO node (name) VALUES ('root'), ('home'), ('about')");
        $pdo->exec('CREATE TABLE setting (k varchar(20) PRIMARY KEY, v varchar(200))');
        $pdo->exec("INSERT INTO setting VALUES ('version', '6.0.14'), ('empty', NULL)");
        $pdo->exec('CREATE VIEW node_names AS SELECT name FROM node');
        return $d;
    };
    // what the site would see: rows of every table, no other table, schema or database of a restore left
    $leftovers = static function (\Xne\Db\Driver $d) use ($pg): array {
        $pdo = $d->pdo();
        if ($pg) {
            return array_map('strval', $pdo->query("SELECT nspname FROM pg_namespace WHERE nspname LIKE 'xne\\_restore\\_%' OR nspname LIKE 'xne\\_old\\_%'")->fetchAll(\PDO::FETCH_COLUMN));
        }
        $like = str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], (string) $pdo->query('SELECT DATABASE()')->fetchColumn()) . '\\_xne\\_%';
        $out = array_map('strval', $pdo->query('SHOW DATABASES LIKE ' . $pdo->quote($like))->fetchAll(\PDO::FETCH_COLUMN));
        foreach ($d->tables() as $t) {
            if (strncmp($t, 'xnr_', 4) === 0 || strncmp($t, 'xno_', 4) === 0) {
                $out[] = $t;
            }
        }
        return $out;
    };

    $tests["$engine: a restore loads fresh tables and swaps them in; later tables and rows go, the view and sequence work"] = static function () use ($settings, $setup, $leftovers, $pg, $engine): void {
        $s = $settings();
        $d = $setup($s);
        $before = $d->fingerprint();
        $dir = t_scratch('swap-' . $engine);
        $meta = $d->dump($dir . '/db.sql.gz');
        \Xne\Db\Driver::verifyDump($dir . '/db.sql.gz', $meta);
        $pdo = $d->pdo();
        $pdo->exec("INSERT INTO node (name) VALUES ('later')");
        $pdo->exec("UPDATE setting SET v = '6.0.15' WHERE k = 'version'");
        $pdo->exec('CREATE TABLE later (x int)');

        $d->restore($dir . '/db.sql.gz');
        t_same('swap', $d->restoreMethod(), 'restored by swap: ' . implode('; ', $d->restoreNotes()));
        $d2 = \Xne\Db\Factory::driver($s);
        t_same($before, $d2->fingerprint(), 'the database is the dump again');
        t_same($meta['tables'], $d2->counts(), 'no table of after the dump is left');
        t_same([], $leftovers($d2), 'no fresh or old table, schema or database is left');
        t_same(3, (int) $d2->pdo()->query('SELECT COUNT(*) FROM node_names')->fetchColumn(), 'the view reads the restored table');
        $d2->pdo()->exec("INSERT INTO node (name) VALUES ('next')");
        t_same(4, (int) $d2->pdo()->query("SELECT id FROM node WHERE name = 'next'")->fetchColumn(), 'the next id follows the restored rows');
        if ($pg) {
            t_same(['node_name', 'node_pkey'], array_map('strval', $d2->pdo()->query("SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'node' ORDER BY indexname")->fetchAll(\PDO::FETCH_COLUMN)), 'the indexes came along');
        }
    };

    $tests["$engine: a dump that fails to load leaves the live tables as they were, and nothing of the restore behind"] = static function () use ($settings, $setup, $leftovers, $engine): void {
        $s = $settings();
        $d = $setup($s);
        $dir = t_scratch('swap-broken-' . $engine);
        $meta = $d->dump($dir . '/db.sql.gz');
        $d->pdo()->exec("INSERT INTO node (name) VALUES ('live')");
        $live = $d->fingerprint();
        // the same dump with a statement that fails after the tables were made
        $broken = $dir . '/broken.sql.gz';
        $out = gzopen($broken, 'wb6');
        \Xne\Db\Driver::readFramed($dir . '/db.sql.gz', static function (string $sql) use ($out): void {
            gzwrite($out, '-- xne-stmt ' . strlen($sql) . "\n" . $sql . "\n");
        });
        $bad = 'INSERT INTO no_such_table VALUES (1)';
        gzwrite($out, '-- xne-stmt ' . strlen($bad) . "\n" . $bad . "\n");
        gzclose($out);

        t_throws(\Xne\XneException::class, static function () use ($d, $broken): void {
            $d->restore($broken);
        }, 'the failed load is reported');
        $d2 = \Xne\Db\Factory::driver($s);
        t_same($live, $d2->fingerprint(), 'the live tables are untouched');
        t_same([], $leftovers($d2), 'the fresh tables are removed');
        t_true($meta['statements'] > 0);
    };

    $tests["$engine: db_restore=inplace restores in place, as before"] = static function () use ($settings, $setup, $engine): void {
        $s = $settings();
        $d = $setup($s);
        $before = $d->fingerprint();
        $dir = t_scratch('swap-inplace-' . $engine);
        $d->dump($dir . '/db.sql.gz');
        $d->pdo()->exec("DELETE FROM node WHERE name = 'home'");
        $d->setSwapRestore(false);
        $d->restore($dir . '/db.sql.gz');
        t_same('in-place', $d->restoreMethod());
        t_same($before, \Xne\Db\Factory::driver($s)->fingerprint());
    };

    if (!$pg) {
        $tests['mysql: a user without CREATE DATABASE swaps in prefixed tables of its own database'] = static function () use ($settings, $setup, $leftovers): void {
            $s = $settings();
            $d = $setup($s);
            $pdo = $d->pdo();
            $user = 'xne_swap_' . bin2hex(random_bytes(3));
            $pw = bin2hex(random_bytes(12));
            try {
                foreach (['localhost', '127.0.0.1', '%'] as $h) {
                    $pdo->exec("CREATE USER '$user'@'$h' IDENTIFIED BY '$pw'");
                    $pdo->exec("GRANT ALL PRIVILEGES ON " . $d->quoteIdent((string) $s['database']) . ".* TO '$user'@'$h'");
                }
            } catch (\PDOException $e) {
                fwrite(STDOUT, "      skipped: the test user cannot be made (" . $e->getMessage() . ")\n");
                return;
            }
            try {
                $before = $d->fingerprint();
                $dir = t_scratch('swap-shadow');
                $limited = ['user' => $user, 'password' => $pw] + $s;
                $l = \Xne\Db\Factory::driver($limited);
                // the site's view is its own user's: on MySQL 8 a view of another definer (root, a SYSTEM_USER) cannot be dropped by it
                $pdo->exec('DROP VIEW node_names');
                $l->pdo()->exec('CREATE VIEW node_names AS SELECT name FROM node');
                $l->dump($dir . '/db.sql.gz');
                $l->pdo()->exec("DELETE FROM setting");
                $l->pdo()->exec('CREATE TABLE later (x int)');
                $l->restore($dir . '/db.sql.gz');
                t_same('swap', $l->restoreMethod());
                t_true((bool) preg_grep('/fresh tables in the live database/', $l->restoreNotes()), 'the note says why: ' . implode('; ', $l->restoreNotes()));
                $l2 = \Xne\Db\Factory::driver($limited);
                t_same($before, $l2->fingerprint());
                t_same([], $leftovers($l2));
                t_same(3, (int) $l2->pdo()->query('SELECT COUNT(*) FROM node_names')->fetchColumn());
            } finally {
                foreach (['localhost', '127.0.0.1', '%'] as $h) {
                    $pdo->exec("DROP USER IF EXISTS '$user'@'$h'");
                }
            }
        };
    }

    // last: the database is left empty (no view of these tests for the next suite on the same database), also after
    // a failed test above
    $tests["$engine: the test database is left empty"] = static function () use ($settings, $empty): void {
        $d = \Xne\Db\Factory::driver($settings());
        $empty($d);
        t_same([], $d->tables());
    };
}
return $tests;

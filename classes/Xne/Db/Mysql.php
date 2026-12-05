<?php
declare(strict_types=1);

namespace Xne\Db;

use Xne\XneException;

/** MySQL and MariaDB (DatabaseImplementation ezmysqli / ezmysql). */
final class Mysql extends Driver
{
    public function engine(): string
    {
        return 'mysql';
    }

    protected function pdoDriverName(): string
    {
        return 'mysql';
    }

    protected function connectPdo(): \PDO
    {
        $dsn = 'mysql:dbname=' . $this->s['database'] . ';charset=utf8mb4';
        if (($this->s['socket'] ?? '') !== '' && $this->s['socket'] !== 'disabled') {
            $dsn .= ';unix_socket=' . $this->s['socket'];
        } else {
            $dsn .= ';host=' . (($this->s['server'] ?? '') !== '' ? $this->s['server'] : 'localhost');
            if (($this->s['port'] ?? '') !== '') {
                $dsn .= ';port=' . (int) $this->s['port'];
            }
        }
        $pdo = new \PDO($dsn, (string) ($this->s['user'] ?? ''), (string) ($this->s['password'] ?? ''), [\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false]);
        // xne's own session (dump, restore, verify) must not be cut by a server-wide statement limit: the sites
        // MariaDB of the 7x cluster has max_statement_time=30, and the dump of a large table is one long SELECT
        // (share.exponential.earth, 2026-12-03: SQLSTATE 1969 while backing up ze_share)
        try {
            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            foreach (self::unlimitedSessionStatements($version) as $sql) {
                try {
                    $pdo->exec($sql);
                } catch (\PDOException $e) {
                    // a server (or proxy) that refuses the variable keeps its limit; the statement that hits it fails as before
                }
            }
        } catch (\PDOException $e) {
        }
        return $pdo;
    }

    /**
     * The statements that lift the per-statement time limit of this session: MariaDB (10.1+) max_statement_time,
     * MySQL (5.7.8+) max_execution_time, which limits SELECT statements only. Nothing for older servers.
     *
     * @return string[]
     */
    public static function unlimitedSessionStatements(string $serverVersion): array
    {
        if (stripos($serverVersion, 'mariadb') !== false) {
            return version_compare(self::numericVersion($serverVersion), '10.1.1', '>=') ? ['SET SESSION max_statement_time=0'] : [];
        }
        $v = self::numericVersion($serverVersion);
        return $v !== '' && version_compare($v, '5.7.8', '>=') ? ['SET SESSION max_execution_time=0'] : [];
    }

    private static function numericVersion(string $serverVersion): string
    {
        // "5.5.5-10.11.6-MariaDB-log" (a replication prefix before MariaDB 11) or "10.11.6-MariaDB" or "8.0.36"
        $s = preg_replace('/^5\.5\.5-/', '', $serverVersion);
        return preg_match('/^(\d+\.\d+\.\d+)/', (string) $s, $m) ? $m[1] : '';
    }

    public function quoteIdent(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    public function tables(): array
    {
        return $this->listByType('BASE TABLE');
    }

    /** @return list<string> */
    private function listByType(string $type): array
    {
        $st = $this->pdo()->query('SHOW FULL TABLES');
        $out = [];
        while (($r = $st->fetch(\PDO::FETCH_NUM)) !== false) {
            if ($r[1] === $type) {
                $out[] = (string) $r[0];
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    public function columns(string $table): array
    {
        $out = [];
        $st = $this->pdo()->query('SHOW COLUMNS FROM ' . $this->quoteIdent($table));
        while (($r = $st->fetch(\PDO::FETCH_NUM)) !== false) {
            $out[] = (string) $r[0];
        }
        return $out;
    }

    protected function dumpInto(callable $emit): void
    {
        $pdo = $this->pdo();
        $emit('SET FOREIGN_KEY_CHECKS=0');
        $emit("SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO'");
        foreach ($this->tables() as $t) {
            $ddl = (string) $pdo->query('SHOW CREATE TABLE ' . $this->quoteIdent($t))->fetch(\PDO::FETCH_NUM)[1];
            $emit($ddl);
            $batch = [];
            $size = 0;
            $this->eachRow('SELECT * FROM ' . $this->quoteIdent($t), function (array $row) use ($emit, $t, &$batch, &$size): void {
                $vals = [];
                foreach ($row as $v) {
                    $vals[] = $this->literal($v);
                }
                $line = '(' . implode(',', $vals) . ')';
                $batch[] = $line;
                $size += strlen($line);
                if (count($batch) >= 200 || $size > 1000000) {
                    $emit('INSERT INTO ' . $this->quoteIdent($t) . ' VALUES ' . implode(',', $batch), $t, count($batch));
                    $batch = [];
                    $size = 0;
                }
            });
            if ($batch) {
                $emit('INSERT INTO ' . $this->quoteIdent($t) . ' VALUES ' . implode(',', $batch), $t, count($batch));
            }
        }
        foreach ($this->listByType('VIEW') as $v) {
            $ddl = (string) $pdo->query('SHOW CREATE VIEW ' . $this->quoteIdent($v))->fetch(\PDO::FETCH_NUM)[1];
            $emit((string) preg_replace('/\sDEFINER=\S+\s/', ' ', $ddl));
        }
        $emit('SET FOREIGN_KEY_CHECKS=1');
    }

    /**
     * The restore by swap (Driver::restore()). The dump is loaded into a fresh database beside the live one when the
     * install's user may create one, else into fresh tables of the live database under a prefix (a hosting panel's
     * user may only use its own database); then one RENAME TABLE statement, which MySQL runs atomically, moves every
     * live table out and every fresh table in. The old tables are dropped after it, the views made again from the
     * dump. Foreign keys (none in the kernel's schema) keep their names per database, so a dump with them is only
     * loaded into a fresh database; without that privilege it is restored in place.
     */
    protected function swapRestore(string $file): bool
    {
        $pdo = $this->pdo();
        $live = (string) ($this->s['database'] ?? '');
        if ($live === '') {
            $this->restoreNotes[] = 'no database name';
            return false;
        }
        $id = self::restoreId();
        $info = self::dumpContents($file, static function (string $sql) use (&$tables, &$foreignKeys, &$views): void {
            if (preg_match('/^CREATE TABLE `((?:[^`]|``)+)`/', $sql, $m)) {
                $tables[] = str_replace('``', '`', $m[1]);
                if (stripos($sql, 'FOREIGN KEY') !== false) {
                    $foreignKeys = true;
                }
            } elseif (self::isViewStatement($sql)) {
                $views = true;
            }
        });
        $tables = (array) ($tables ?? []);

        // a fresh database beside the live one, with the live one's character set
        $fresh = self::freshDatabaseName($live, $id);
        $cs = $pdo->query('SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ' . $pdo->quote($live))->fetch(\PDO::FETCH_NUM);
        $inDatabase = true;
        try {
            $pdo->exec('CREATE DATABASE ' . $this->quoteIdent($fresh) . ($cs ? ' CHARACTER SET ' . $cs[0] . ' COLLATE ' . $cs[1] : ''));
        } catch (\PDOException $e) {
            $inDatabase = false;
            $this->restoreNotes[] = 'no fresh database (' . $this->clean($e->getMessage()) . '): fresh tables in the live database';
        }
        if (!$inDatabase) {
            if (!empty($foreignKeys)) {
                $this->restoreNotes[] = 'the dump has foreign keys, whose names a second set of tables in one database cannot take: restored in place';
                return false;
            }
            foreach ($tables as $t) {
                if (strlen(self::shadowName($t, $id)) > 64) {
                    $this->restoreNotes[] = "the table name $t is too long for a prefix: restored in place";
                    return false;
                }
            }
        }
        $freshName = function (string $t) use ($inDatabase, $fresh, $id): string {
            return $inDatabase ? $this->quoteIdent($fresh) . '.' . $this->quoteIdent($t) : $this->quoteIdent(self::shadowName($t, $id));
        };
        $oldName = function (string $t) use ($inDatabase, $fresh, $id): string {
            $old = 'xno_' . $id . '_' . substr(md5($t), 0, 24);
            return $inDatabase ? $this->quoteIdent($fresh) . '.' . $this->quoteIdent($old) : $this->quoteIdent($old);
        };
        $cleanFresh = function () use ($pdo, $inDatabase, $fresh, $tables, $freshName): void {
            try {
                $pdo->exec('USE ' . $this->quoteIdent((string) $this->s['database']));
                if ($inDatabase) {
                    $pdo->exec('DROP DATABASE IF EXISTS ' . $this->quoteIdent($fresh));
                } else {
                    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
                    foreach ($tables as $t) {
                        $pdo->exec('DROP TABLE IF EXISTS ' . $freshName($t));
                    }
                }
            } catch (\Throwable $e) {
                $this->restoreNotes[] = 'the fresh tables could not be removed: ' . $this->clean($e->getMessage());
            }
        };

        // 1. the dump into the fresh tables; the live ones are not touched
        $viewSql = [];
        try {
            if ($inDatabase) {
                $pdo->exec('USE ' . $this->quoteIdent($fresh));
            }
            self::readFramed($file, function (string $sql) use ($pdo, $inDatabase, $id, &$viewSql): void {
                if (self::isViewStatement($sql)) {
                    $viewSql[] = $sql;
                    return;
                }
                $pdo->exec($inDatabase ? $sql : self::prefixStatement($sql, $id));
            });
            $pdo->exec('USE ' . $this->quoteIdent($live));
            foreach ($tables as $t) {
                $n = (int) $pdo->query('SELECT COUNT(*) FROM ' . $freshName($t))->fetchColumn();
                if ($n !== ($info['tables'][$t] ?? 0)) {
                    throw new XneException("the fresh table $t has $n rows, " . ($info['tables'][$t] ?? 0) . ' expected');
                }
            }
        } catch (\Throwable $e) {
            $cleanFresh();
            throw new XneException('the restore of the mysql database failed while loading the dump; the live tables are unchanged: ' . $this->clean($e->getMessage()));
        }

        // 2. one RENAME TABLE: every live table out, every fresh table in
        $liveTables = $this->tables();
        if (!$inDatabase) {
            // the fresh tables are in the live database too: they are not moved out
            $shadows = array_map(static function (string $t) use ($id): string {
                return self::shadowName($t, $id);
            }, $tables);
            $liveTables = array_values(array_diff($liveTables, $shadows));
        }
        $pairs = [];
        foreach ($liveTables as $t) {
            $pairs[] = $this->quoteIdent($live) . '.' . $this->quoteIdent($t) . ' TO ' . $oldName($t);
        }
        foreach ($tables as $t) {
            $pairs[] = $freshName($t) . ' TO ' . $this->quoteIdent($live) . '.' . $this->quoteIdent($t);
        }
        try {
            $pdo->exec('RENAME TABLE ' . implode(', ', $pairs));
        } catch (\Throwable $e) {
            $cleanFresh();
            throw new XneException('the restore of the mysql database failed at the swap; the live tables are unchanged: ' . $this->clean($e->getMessage()));
        }

        // 3. the old tables go, the views are made again from the dump
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            if ($inDatabase) {
                $pdo->exec('DROP DATABASE IF EXISTS ' . $this->quoteIdent($fresh));
            } else {
                foreach ($liveTables as $t) {
                    $pdo->exec('DROP TABLE IF EXISTS ' . $oldName($t));
                }
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        } catch (\Throwable $e) {
            throw new XneException('the mysql database was swapped in, but cleaning up after it failed: ' . $this->clean($e->getMessage()));
        }
        // the views of the dump in place of the live ones; a view names its tables, so one that cannot be dropped
        // (MySQL 8: another definer with SYSTEM_USER) reads the restored tables all the same: a note, not a failure
        foreach ($this->listByType('VIEW') as $v) {
            try {
                $pdo->exec('DROP VIEW ' . $this->quoteIdent($v));
            } catch (\Throwable $e) {
                $this->restoreNotes[] = "the view $v was kept: " . $this->clean($e->getMessage());
            }
        }
        foreach ($viewSql as $sql) {
            try {
                $pdo->exec($sql);
            } catch (\Throwable $e) {
                if (stripos($e->getMessage(), 'already exists') === false) {
                    throw new XneException('the mysql database was swapped in, but a view of the dump could not be made: ' . $this->clean($e->getMessage()));
                }
            }
        }
        return true;
    }

    /** A view's DDL of the dump (SHOW CREATE VIEW: "CREATE ALGORITHM=... SQL SECURITY ... VIEW `v` AS ..."). */
    public static function isViewStatement(string $sql): bool
    {
        return strncasecmp($sql, 'CREATE TABLE', 12) !== 0 && preg_match('/^CREATE\s(?:[^`(]*\s)?VIEW\s+`/i', $sql) === 1;
    }

    /** The fresh database of a restore: the live name (cut to fit 64) and "_xne_<id>". */
    public static function freshDatabaseName(string $live, string $id): string
    {
        return substr($live, 0, 64 - 5 - strlen($id)) . '_xne_' . $id;
    }

    /** The fresh table of a restore in the live database. */
    public static function shadowName(string $table, string $id): string
    {
        return 'xnr_' . $id . '_' . $table;
    }

    /** A statement of the dump on the fresh tables in the live database: CREATE TABLE and INSERT INTO renamed. */
    public static function prefixStatement(string $sql, string $id): string
    {
        return (string) preg_replace_callback('/^(CREATE TABLE |INSERT INTO )`((?:[^`]|``)+)`/', static function (array $m) use ($id): string {
            return $m[1] . '`' . str_replace('`', '``', self::shadowName(str_replace('``', '`', $m[2]), $id)) . '`';
        }, $sql, 1);
    }

    /** MySQL has no transactional DDL: the restore drops and recreates every table with foreign keys off. */
    protected function dropAll(): void
    {
        $pdo = $this->pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($this->listByType('VIEW') as $v) {
            $pdo->exec('DROP VIEW ' . $this->quoteIdent($v));
        }
        foreach ($this->tables() as $t) {
            $pdo->exec('DROP TABLE ' . $this->quoteIdent($t));
        }
    }

    protected function afterRestore(bool $ok): void
    {
        try {
            $this->pdo()->exec('SET FOREIGN_KEY_CHECKS=1');
        } catch (\Throwable $e) {
        }
    }
}

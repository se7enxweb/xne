<?php
declare(strict_types=1);

namespace Xne\Db;

use Xne\XneException;

/**
 * PostgreSQL (DatabaseImplementation ezpostgresql), schema of the connection's search_path (public). The dump is
 * built from the catalog: sequences with their positions, tables with columns and defaults, data, then constraints,
 * indexes, sequence ownership and views. Rows are read through a server-side cursor inside one read-only
 * REPEATABLE READ transaction, so the dump is one consistent snapshot and its memory stays bounded. The restore runs in one transaction, so it either completes or changes
 * nothing.
 */
final class Pgsql extends Driver
{
    public function engine(): string
    {
        return 'postgresql';
    }

    protected function pdoDriverName(): string
    {
        return 'pgsql';
    }

    protected function connectPdo(): \PDO
    {
        $host = ($this->s['server'] ?? '') !== '' ? $this->s['server'] : 'localhost';
        if (($this->s['socket'] ?? '') !== '' && $this->s['socket'] !== 'disabled' && is_dir($this->s['socket'])) {
            $host = $this->s['socket'];
        }
        $dsn = 'pgsql:host=' . $host . ';dbname=' . $this->s['database'];
        if (($this->s['port'] ?? '') !== '') {
            $dsn .= ';port=' . (int) $this->s['port'];
        }
        return new \PDO($dsn, (string) ($this->s['user'] ?? ''), (string) ($this->s['password'] ?? ''));
    }

    public function quoteIdent(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /** @return list<string> */
    private function rels(string $kinds): array
    {
        $st = $this->pdo()->query("SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = current_schema() AND c.relkind IN ($kinds) ORDER BY c.relname");
        return array_map('strval', $st->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function tables(): array
    {
        return $this->rels("'r','p'");
    }

    public function columns(string $table): array
    {
        $st = $this->pdo()->prepare("SELECT a.attname FROM pg_attribute a WHERE a.attrelid = (quote_ident(current_schema()) || '.' || quote_ident(?))::regclass
            AND a.attnum > 0 AND NOT a.attisdropped ORDER BY a.attnum");
        $st->execute([$table]);
        return array_map('strval', $st->fetchAll(\PDO::FETCH_COLUMN));
    }


    /** json columns cannot be compared: the rows are ordered by their text form. */
    protected function orderedSelect(string $table, array $cols): string
    {
        return 'SELECT x.* FROM ' . $this->quoteIdent($table) . ' AS x ORDER BY x::text';
    }
    private function oid(string $table): int
    {
        $st = $this->pdo()->prepare("SELECT (quote_ident(current_schema()) || '.' || quote_ident(?))::regclass::oid");
        $st->execute([$table]);
        return (int) $st->fetchColumn();
    }

    /** @param mixed $v */
    public function literal($v): string
    {
        if (is_resource($v)) {
            return "'\\x" . bin2hex((string) stream_get_contents($v)) . "'::bytea";
        }
        return parent::literal($v);
    }

    protected function dumpInto(callable $emit): void
    {
        $pdo = $this->pdo();
        $emit('SET client_encoding = \'UTF8\'');
        foreach ($this->rels("'S'") as $seq) {
            $q = $this->quoteIdent($seq);
            $p = $pdo->query("SELECT increment_by, min_value, max_value, start_value, cache_size, cycle FROM pg_sequences
                WHERE schemaname = current_schema() AND sequencename = " . $pdo->quote($seq))->fetch(\PDO::FETCH_ASSOC);
            $emit("CREATE SEQUENCE $q INCREMENT BY $p[increment_by] MINVALUE $p[min_value] MAXVALUE $p[max_value] START WITH $p[start_value] CACHE $p[cache_size]" . ($p['cycle'] ? ' CYCLE' : ''));
            $pos = $pdo->query("SELECT last_value, is_called FROM $q")->fetch(\PDO::FETCH_ASSOC);
            $emit("SELECT setval('" . str_replace("'", "''", $q) . "', $pos[last_value], " . ($pos['is_called'] ? 'true' : 'false') . ')');
        }
        $late = [];
        foreach ($this->tables() as $t) {
            $oid = $this->oid($t);
            $cols = $pdo->query("SELECT a.attname, format_type(a.atttypid, a.atttypmod) AS type, a.attnotnull, pg_get_expr(d.adbin, d.adrelid) AS def,
                    a.attidentity, a.attgenerated
                FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
                WHERE a.attrelid = $oid AND a.attnum > 0 AND NOT a.attisdropped ORDER BY a.attnum")->fetchAll(\PDO::FETCH_ASSOC);
            $defs = [];
            $identity = false;
            $names = [];
            foreach ($cols as $c) {
                $d = $this->quoteIdent($c['attname']) . ' ' . $c['type'];
                if ($c['attidentity'] === 'a' || $c['attidentity'] === 'd') {
                    $d .= ' GENERATED ' . ($c['attidentity'] === 'a' ? 'ALWAYS' : 'BY DEFAULT') . ' AS IDENTITY';
                    $identity = true;
                } elseif (($c['attgenerated'] ?? '') === 's') {
                    $d .= ' GENERATED ALWAYS AS (' . $c['def'] . ') STORED';
                } elseif ($c['def'] !== null) {
                    $d .= ' DEFAULT ' . $c['def'];
                }
                if ($c['attnotnull']) {
                    $d .= ' NOT NULL';
                }
                $defs[] = $d;
                if (($c['attgenerated'] ?? '') !== 's') {
                    $names[] = $this->quoteIdent($c['attname']);
                }
            }
            $qt = $this->quoteIdent($t);
            $emit("CREATE TABLE $qt (\n    " . implode(",\n    ", $defs) . "\n)");
            $colList = implode(', ', $names);
            $batch = [];
            $size = 0;
            $ins = "INSERT INTO $qt ($colList)" . ($identity ? ' OVERRIDING SYSTEM VALUE' : '') . ' VALUES ';
            $this->eachRow("SELECT $colList FROM $qt", function (array $row) use ($emit, $t, $ins, &$batch, &$size): void {
                $vals = [];
                foreach ($row as $v) {
                    $vals[] = $this->literal($v);
                }
                $line = '(' . implode(',', $vals) . ')';
                $batch[] = $line;
                $size += strlen($line);
                if (count($batch) >= 200 || $size > 1000000) {
                    $emit($ins . implode(',', $batch), $t, count($batch));
                    $batch = [];
                    $size = 0;
                }
            });
            if ($batch) {
                $emit($ins . implode(',', $batch), $t, count($batch));
            }
            if ($identity) {
                foreach ($cols as $c) {
                    if ($c['attidentity'] === 'a' || $c['attidentity'] === 'd') {
                        $col = $this->quoteIdent($c['attname']);
                        $emit("SELECT setval(pg_get_serial_sequence('" . str_replace("'", "''", $qt) . "', '" . str_replace("'", "''", $c['attname']) . "'), COALESCE((SELECT MAX($col) FROM $qt), 1), (SELECT COUNT(*) > 0 FROM $qt))");
                    }
                }
            }
            foreach ($pdo->query("SELECT conname, contype, pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conrelid = $oid ORDER BY contype = 'f', conname")->fetchAll(\PDO::FETCH_ASSOC) as $con) {
                $sql = "ALTER TABLE $qt ADD CONSTRAINT " . $this->quoteIdent($con['conname']) . ' ' . $con['def'];
                if ($con['contype'] === 'f') {
                    $late[] = $sql;
                } else {
                    $emit($sql);
                }
            }
            foreach ($pdo->query("SELECT pg_get_indexdef(i.indexrelid) FROM pg_index i
                    WHERE i.indrelid = $oid AND NOT EXISTS (SELECT 1 FROM pg_constraint c WHERE c.conindid = i.indexrelid AND c.conrelid = $oid)
                    ORDER BY i.indexrelid")->fetchAll(\PDO::FETCH_COLUMN) as $idx) {
                $emit((string) $idx);
            }
        }
        foreach ($late as $sql) {
            $emit($sql);
        }
        foreach ($pdo->query("SELECT s.relname AS seq, t.relname AS tbl, a.attname AS col FROM pg_depend d
                JOIN pg_class s ON s.oid = d.objid AND s.relkind = 'S' JOIN pg_namespace n ON n.oid = s.relnamespace
                JOIN pg_class t ON t.oid = d.refobjid JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = d.refobjsubid
                WHERE d.deptype = 'a' AND n.nspname = current_schema()")->fetchAll(\PDO::FETCH_ASSOC) as $o) {
            $emit('ALTER SEQUENCE ' . $this->quoteIdent($o['seq']) . ' OWNED BY ' . $this->quoteIdent($o['tbl']) . '.' . $this->quoteIdent($o['col']));
        }
        foreach ($this->rels("'v'") as $v) {
            $def = (string) $pdo->query("SELECT pg_get_viewdef(" . $pdo->quote($v) . "::regclass, true)")->fetchColumn();
            $emit('CREATE VIEW ' . $this->quoteIdent($v) . ' AS ' . rtrim(trim($def), ';'));
        }
    }

    /** Rows fetched per FETCH from the cursor: the most rows held in memory at once. */
    private const FETCH_ROWS = 500;

    /** @var int */
    private $cursors = 0;

    /**
     * Through a server-side cursor, FETCH_ROWS rows at a time. pdo_pgsql runs a plain query() with libpq's PQexec,
     * which receives the whole result set into the client's memory before the first row is read: a dump of a large
     * table (ezsearch_object_word_link, ezcontentobject_attribute) grew xne to several GB (killed by earlyoom on
     * 2026-11-28). A cursor needs a transaction; the dump runs in one (beforeDump), anything else gets its own. Works
     * through pgbouncer in transaction pooling mode, as the cursor lives inside the transaction.
     */
    protected function eachRow(string $sql, callable $onRow): void
    {
        $pdo = $this->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        $cur = 'xne_cursor_' . (++$this->cursors);
        try {
            $pdo->exec("DECLARE $cur NO SCROLL CURSOR FOR $sql");
            do {
                $st = $pdo->query('FETCH FORWARD ' . self::FETCH_ROWS . " FROM $cur");
                $n = 0;
                while (($row = $st->fetch(\PDO::FETCH_NUM)) !== false) {
                    $n++;
                    $onRow($row);
                }
                $st->closeCursor();
                $st = null;
            } while ($n === self::FETCH_ROWS);
            $pdo->exec("CLOSE $cur");
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        if ($own) {
            $pdo->commit();
        }
    }

    /** The whole dump reads one snapshot (REPEATABLE READ, READ ONLY), so tables written meanwhile stay consistent. */
    protected function beforeDump(): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    }

    protected function afterDump(bool $ok): void
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) {
            $ok ? $pdo->commit() : $pdo->rollBack();
        }
    }

    /**
     * The restore by swap (Driver::restore()). The dump is loaded into a fresh schema of the live database (its
     * statements name no schema; the search path points them there, and the index definitions, which name the schema
     * they were dumped from, are pointed there too), outside any transaction, so the site reads its old tables
     * meanwhile without waiting on a lock. Then one short transaction drops the live views, moves every live table
     * and sequence into an old schema and every fresh relation into the live schema (ALTER ... SET SCHEMA changes no
     * data; a table's indexes, constraints and owned sequences move with it), and the old schema is dropped after it.
     * Without the privilege to create a schema the restore runs in place, in one transaction, as before.
     */
    protected function swapRestore(string $file): bool
    {
        $pdo = $this->pdo();
        $id = self::restoreId();
        $live = (string) $pdo->query('SELECT current_schema()')->fetchColumn();
        if ($live === '') {
            $this->restoreNotes[] = 'no current schema';
            return false;
        }
        $liveQ = (string) $pdo->query('SELECT quote_ident(current_schema())')->fetchColumn();
        $path = (string) $pdo->query('SHOW search_path')->fetchColumn();
        $fresh = 'xne_restore_' . $id;
        $old = 'xne_old_' . $id;
        try {
            $pdo->exec('CREATE SCHEMA ' . $this->quoteIdent($fresh));
        } catch (\PDOException $e) {
            $this->restoreNotes[] = 'no fresh schema (' . $this->clean($e->getMessage()) . '): restored in place';
            return false;
        }
        $dropFresh = function () use ($pdo, $fresh, $path): void {
            try {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $pdo->exec('SET search_path TO ' . $path);
                $pdo->exec('DROP SCHEMA IF EXISTS ' . $this->quoteIdent($fresh) . ' CASCADE');
            } catch (\Throwable $e) {
                $this->restoreNotes[] = "the schema $fresh could not be removed: " . $this->clean($e->getMessage());
            }
        };

        // 1. the dump into the fresh schema; the live tables are not touched
        $tables = [];
        try {
            $pdo->exec('SET search_path TO ' . $this->quoteIdent($fresh));
            $info = self::dumpContents($file, function (string $sql) use ($pdo, $liveQ, $fresh, &$tables): void {
                if (preg_match('/^CREATE TABLE "((?:[^"]|"")+)"/', $sql, $m)) {
                    $tables[] = str_replace('""', '"', $m[1]);
                }
                $pdo->exec(self::intoSchema($sql, $liveQ, $this->quoteIdent($fresh)));
            });
            foreach ($tables as $t) {
                $n = (int) $pdo->query('SELECT COUNT(*) FROM ' . $this->quoteIdent($fresh) . '.' . $this->quoteIdent($t))->fetchColumn();
                if ($n !== ($info['tables'][$t] ?? 0)) {
                    throw new XneException("the fresh table $t has $n rows, " . ($info['tables'][$t] ?? 0) . ' expected');
                }
            }
            $pdo->exec('SET search_path TO ' . $path);
        } catch (\Throwable $e) {
            $dropFresh();
            throw new XneException('the restore of the postgresql database failed while loading the dump; the live tables are unchanged: ' . $this->clean($e->getMessage()));
        }

        // 2. one short transaction: the live relations out, the fresh ones in
        $rels = function (string $schema, string $kinds) use ($pdo): array {
            $st = $pdo->prepare("SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = ? AND c.relkind IN ($kinds)
                AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.objid = c.oid AND d.classid = 'pg_class'::regclass AND d.deptype IN ('a', 'i'))
                ORDER BY c.relname");
            $st->execute([$schema]);
            return array_map('strval', $st->fetchAll(\PDO::FETCH_COLUMN));
        };
        try {
            $pdo->beginTransaction();
            $pdo->exec("SET LOCAL lock_timeout = '60s'");
            $pdo->exec('CREATE SCHEMA ' . $this->quoteIdent($old));
            foreach ($rels($live, "'v','m'") as $v) {
                $pdo->exec('DROP ' . ($this->relkind($live, $v) === 'm' ? 'MATERIALIZED VIEW' : 'VIEW') . ' IF EXISTS ' . $this->quoteIdent($live) . '.' . $this->quoteIdent($v) . ' CASCADE');
            }
            // tables first (their owned sequences move with them), then the sequences of no table
            foreach ($rels($live, "'r','p'") as $t) {
                $pdo->exec('ALTER TABLE ' . $this->quoteIdent($live) . '.' . $this->quoteIdent($t) . ' SET SCHEMA ' . $this->quoteIdent($old));
            }
            foreach ($rels($live, "'S'") as $s) {
                $pdo->exec('ALTER SEQUENCE ' . $this->quoteIdent($live) . '.' . $this->quoteIdent($s) . ' SET SCHEMA ' . $this->quoteIdent($old));
            }
            foreach ($rels($fresh, "'r','p'") as $t) {
                $pdo->exec('ALTER TABLE ' . $this->quoteIdent($fresh) . '.' . $this->quoteIdent($t) . ' SET SCHEMA ' . $this->quoteIdent($live));
            }
            foreach ($rels($fresh, "'S'") as $s) {
                $pdo->exec('ALTER SEQUENCE ' . $this->quoteIdent($fresh) . '.' . $this->quoteIdent($s) . ' SET SCHEMA ' . $this->quoteIdent($live));
            }
            foreach ($rels($fresh, "'v'") as $v) {
                $pdo->exec('ALTER VIEW ' . $this->quoteIdent($fresh) . '.' . $this->quoteIdent($v) . ' SET SCHEMA ' . $this->quoteIdent($live));
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $dropFresh();
            try {
                $pdo->exec('DROP SCHEMA IF EXISTS ' . $this->quoteIdent($old) . ' CASCADE');
            } catch (\Throwable $e2) {
            }
            throw new XneException('the restore of the postgresql database failed at the swap; the live tables are unchanged: ' . $this->clean($e->getMessage()));
        }

        // 3. the old tables and the empty fresh schema go
        try {
            $pdo->exec('DROP SCHEMA ' . $this->quoteIdent($old) . ' CASCADE');
            $pdo->exec('DROP SCHEMA ' . $this->quoteIdent($fresh) . ' CASCADE');
        } catch (\Throwable $e) {
            throw new XneException('the postgresql database was swapped in, but cleaning up after it failed: ' . $this->clean($e->getMessage()));
        }
        return true;
    }

    /** The kind of a relation of $schema (r, p, v, m, S ...). */
    private function relkind(string $schema, string $name): string
    {
        $st = $this->pdo()->prepare('SELECT c.relkind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ? AND c.relname = ?');
        $st->execute([$schema, $name]);
        return (string) $st->fetchColumn();
    }

    /**
     * A statement of the dump for the fresh schema: the index definitions (pg_get_indexdef()) name the schema of the
     * table they were dumped from ("CREATE INDEX x ON public.t USING ..."), which becomes the fresh schema; every other
     * statement names no schema and lands there through the search path.
     */
    public static function intoSchema(string $sql, string $fromQ, string $toQ): string
    {
        if (!preg_match('/^CREATE (?:UNIQUE )?INDEX /', $sql)) {
            return $sql;
        }
        return (string) preg_replace('/ ON (ONLY )?' . preg_quote($fromQ, '/') . '\./', ' ON $1' . str_replace(['\\', '$'], ['\\\\', '\\$'], $toQ) . '.', $sql, 1);
    }

    protected function beforeRestore(): void
    {
        $this->pdo()->beginTransaction();
    }

    protected function dropAll(): void
    {
        $pdo = $this->pdo();
        foreach ($this->rels("'v','m'") as $v) {
            $pdo->exec('DROP VIEW IF EXISTS ' . $this->quoteIdent($v) . ' CASCADE');
        }
        foreach ($this->tables() as $t) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $this->quoteIdent($t) . ' CASCADE');
        }
        foreach ($this->rels("'S'") as $s) {
            $pdo->exec('DROP SEQUENCE IF EXISTS ' . $this->quoteIdent($s) . ' CASCADE');
        }
    }

    protected function afterRestore(bool $ok): void
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) {
            $ok ? $pdo->commit() : $pdo->rollBack();
        }
    }
}

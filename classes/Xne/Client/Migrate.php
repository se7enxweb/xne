<?php
declare(strict_types=1);

namespace Xne\Client;

use Xne\Config;
use Xne\Db\Driver;
use Xne\Db\Factory;
use Xne\Fs;
use Xne\Source\Ranker;
use Xne\Version;
use Xne\XneException;

/**
 * Migrate: an older product (eZ Publish 3.10 / 4.x / Community Project / 5.x legacy-only / 5.x hybrid) to Exponential
 * 6.0.15 or newer in a new tree (doc/legacy-upgrades.md, section 2):
 *
 *   plan    product, database preflight, the historical chain, extensions, settings, PHP, the steps
 *   apply   lock, verified database dump + listing of the old tree, stage = the release + carried files, the
 *           kernel's libraries stage, the chain (SQL files, repair scripts), the kernel's exp:upgrade, autoloads,
 *           caches, health in the stage, the swap (or, for a hybrid, the new folder), health URLs
 *   failure the database restored, the old tree back in place by rename; the stage kept as <root>.xne-failed-<id>
 *
 * The old tree is never written: moved aside whole, it is the files backup, and a rollback is byte-exact.
 */
final class Migrate
{
    /** Carried from the old tree (doc 14.7, 15.5); everything else comes from the release. */
    public const CARRY = ['settings/override', 'settings/siteaccess', 'config.php', 'config.cluster.php', 'var'];

    /** Never carried: caches and generated files the new code rebuilds. */
    public const NEVER = ['var/cache', 'var/autoload', 'var/log', 'var/storage/sqlite3/.xne', 'var/backup'];

    /** Designs the release ships (never carried, even when the old tree has them). */
    public const SHIPPED_DESIGNS = ['admin', 'admin2', 'admin3', 'admin4', 'admin4l', 'base', 'standard', 'classic', 'user'];

    /** @var Config */
    private $cfg;
    /** @var callable|null */
    private $progress;
    /** @var string|null */
    private $failAfter;

    public function __construct(Config $cfg, ?callable $progress = null)
    {
        $this->cfg = $cfg;
        $this->progress = $progress;
        $f = getenv('XNE_TEST_FAIL_AFTER');
        $this->failAfter = $f === false || $f === '' ? null : $f;
    }

    private function say(string $m): void
    {
        if ($this->progress) {
            ($this->progress)($m);
        }
    }

    private function checkpoint(string $step): void
    {
        if ($this->failAfter === $step) {
            throw new XneException("forced failure after the step \"$step\" (XNE_TEST_FAIL_AFTER)");
        }
    }

    /**
     * The plan of a migration (the same shape as Plan::$data, method "migrate").
     * @param array<string,mixed> $det Detect::run() of the install
     * @param array<string,string> $opt to, channel, into, schema-version, accept, refresh
     */
    public static function plan(Config $cfg, array $det, array $opt, ?callable $progress = null): Plan
    {
        $p = new Plan();
        $p->detect = $det;
        $prod = $det['product'];
        $legacy = (string) $prod['legacy_root'];
        $warnings = [];
        $blocked = [];
        $d = [
            'root' => $det['root'],
            'product' => $prod,
            'install' => ['version' => $det['version'], 'type' => $det['install_type'], 'php' => $det['php']['cli'],
                'databases' => $det['databases'], 'owner' => $det['owner']['user'], 'extensions' => count($det['extensions'])],
            'method' => 'migrate',
            'up_to_date' => false,
            'blocked' => [],
            'warnings' => [],
        ];

        // the target: a release with the kernel's exp:upgrade (6.0.15 or newer)
        $ranker = new Ranker($cfg);
        [$src, $refs] = $ranker->first(($opt['refresh'] ?? '') === '1');
        $p->source = $src;
        $channel = $opt['channel'] ?? $cfg->get('channel');
        $ref = Ranker::target($refs, '6.0.0', $channel, $opt['to'] ?? '');
        if ($ref === null || (($opt['to'] ?? '') === '' && Version::compare((string) ($ref['version'] ?? $ref['ref']), '6.0.15') < 0 && $channel === 'stable')) {
            // no stable release with exp:upgrade yet: the main branch, said so
            $main = Ranker::target($refs, '6.0.0', 'main', '');
            if ($main !== null) {
                $warnings[] = 'no stable release with the kernel\'s exp:upgrade (6.0.15) yet: the target is the main branch; pass --to=v6.0.15 once it is released';
                $ref = $main;
                $channel = 'main';
            }
        }
        $d['sources'] = $ranker->report;
        $d['channel'] = ($opt['to'] ?? '') !== '' ? 'ref' : $channel;
        if ($ref === null) {
            throw XneException::refused('no target release found for the migration (sources: ' . json_encode($ranker->report) . ')');
        }
        $rel = Release::ensure($cfg, $src, $ref, $progress);
        $p->target = $rel;
        $tree = $rel->tree();
        $d['target'] = ['ref' => $ref['ref'], 'kind' => $ref['kind'], 'sha' => $rel->meta['sha'], 'version' => $rel->version(), 'source' => $src->name(), 'files' => count($rel->files())];
        if (!is_file($tree . '/bin/php/upgrade.php')) {
            $blocked[] = 'the target ' . $rel->version() . ' has no bin/php/upgrade.php (exp:upgrade): a migration needs 6.0.15 or newer (--channel=main or --to=v6.0.15)';
        }

        // where the new tree goes
        $root = (string) $det['root'];
        if ($prod['id'] === Product::EZ5_HYBRID) {
            $into = (string) ($opt['into'] ?? '');
            if ($into === '') {
                $blocked[] = 'a hybrid project is left as it is: name the folder of the new standalone install with --into=<dir> (for example ' . dirname($root) . '/' . basename($root) . '-exponential)';
            } else {
                $into = rtrim($into, '/');
                if (file_exists($into)) {
                    $blocked[] = "--into=$into exists: name a folder that does not exist yet";
                } elseif (!is_dir(dirname($into))) {
                    $blocked[] = '--into: the folder ' . dirname($into) . ' does not exist';
                }
            }
            $d['into'] = $into;
            $d['layout'] = 'new folder (the hybrid project stays as it is)';
        } else {
            $d['into'] = $root;
            $d['layout'] = 'swap in place (the old tree is kept whole next to it as the files backup)';
            if (is_link($root)) {
                $blocked[] = "$root is a link: migrate the folder it leads to (" . (string) realpath($root) . ')';
            }
        }

        // the database (a hybrid's is Symfony's Doctrine connection: it overwrote the legacy settings, table 15.6)
        $dbs = self::dbSettings($prod);
        $drv = null;
        $db = ['engine' => $dbs[0]['engine'] ?? 'unknown'];
        if (count($dbs) > 1) {
            $warnings[] = count($dbs) . ' databases in the settings (siteaccesses with their own): only the first, ' . $dbs[0]['database'] . ', is migrated; the others need a run each';
        }
        try {
            if ($dbs === []) {
                throw new XneException('no database settings in ' . $legacy . '/settings');
            }
            $drv = Factory::driver($dbs[0]);
            $site = $drv->siteVersion();
            $sv = LegacyChain::schemaVersion($site, $opt['schema-version'] ?? null);
            $db['site_version'] = $site;
            $db['schema'] = $sv['version'];
            $warnings = array_merge($warnings, $sv['warnings']);
            $pre = LegacyPreflight::run($drv, $legacy, $sv['version']);
            $db['facts'] = $pre['facts'];
            $db['charset'] = $pre['charset'];
            $traps = $pre['traps'];
            $db['chain'] = LegacyChain::plan($tree, $drv->engine(), $sv['version'], $pre['facts'], $sv['tolerant_until']);
            $db['phase_c'] = self::phaseC($pre['charset']);
        } catch (XneException $e) {
            $blocked[] = 'database: ' . $e->getMessage();
            $traps = [];
            $db['chain'] = [];
            $db['phase_c'] = [];
        }
        $d['database'] = $db;

        // extensions, settings
        $ext = LegacyExtensions::classify($legacy, $tree);
        $d['extensions'] = $ext;
        $d['composer_require'] = LegacyExtensions::requires($ext);
        foreach ($ext as $e) {
            if ($e['action'] === 'missing') {
                $warnings[] = 'ActiveExtensions names ' . $e['name'] . ', which is not in extension/ and not known: it is left out';
            }
        }
        $d['settings'] = LegacySettings::plan($legacy, $ext, ['charset_converted' => in_array('charset', array_column($d['database']['phase_c'], 'id'), true)]);
        if ($prod['id'] === Product::EZ5_HYBRID) {
            $d['settings'] = array_merge($d['settings'], Hybrid::settingsOps($root));
        }
        foreach ($d['settings'] as $o) {
            if ($o['op'] === 'warn') {
                $warnings[] = $o['file'] . ': ' . $o['message'];
            }
        }
        $d['carry'] = self::carryList($legacy, $tree, $ext);

        // PHP: the kernel's tools run with a PHP the target accepts; the web server's PHP must follow at the swap
        $php = Kernel::selectPhp($cfg, $legacy, $tree);
        $d['php'] = $php;
        if ($php['binary'] === null) {
            $blocked[] = 'php: ' . $php['reason'];
        }
        $web = Kernel::webPhpInfo($legacy);
        $min = Kernel::platformMinimum($tree);
        $d['php_jump'] = ['web' => $web, 'target_min' => $min !== null ? intdiv($min, 10000) . '.' . intdiv($min % 10000, 100) : null,
            'guidance' => self::phpGuidance($web, $min)];

        // traps
        foreach (Traps::blocking($traps, array_filter(array_map('trim', explode(',', (string) ($opt['accept'] ?? ''))), 'strlen')) as $t) {
            $blocked[] = 'trap ' . $t['id'] . ': ' . $t['message'] . ($t['fix'] !== '' ? ' (fix: ' . $t['fix'] . ')' : '');
        }
        if ($prod['id'] === Product::EZ5_HYBRID) {
            $traps[] = ['id' => 'hybrid-shared-database', 'level' => 'warn',
                'message' => 'the hybrid project and the new install share the database: once the migration has run, the Symfony front end of the old project no longer works with it',
                'fix' => 'switch the web server\'s document root to ' . ($d['into'] ?: '--into') . ' right after the migration (the plan prints the line), or migrate a copy of the database first'];
            $d['symfony'] = Hybrid::inventory($root);
        }
        $d['traps'] = $traps;
        $d['backup'] = ['keep' => $cfg->int('backup_keep'), 'dir' => (new Backup($cfg, $root))->dir(), 'files' => 'the old tree, kept whole next to the install'];
        $d['steps'] = self::steps($d);
        $d['on_failure'] = 'automatic rollback: database restored from the verified dump; the old tree put back by rename (byte-exact), the new one kept as <root>.xne-failed-<id>';
        $d['blocked'] = $blocked;
        $d['warnings'] = $warnings;
        $p->data = $d;
        return $p;
    }

    /**
     * The database settings of the old install: a hybrid's Doctrine connection, else the legacy tree's INI.
     * @param array<string,mixed> $prod @return list<array<string,string>>
     */
    public static function dbSettings(array $prod): array
    {
        if (($prod['id'] ?? '') === Product::EZ5_HYBRID) {
            $s = Hybrid::dbSettings((string) $prod['root']);
            if ($s !== null) {
                return [$s];
            }
        }
        return Factory::settings((string) $prod['legacy_root']);
    }

    /** Phase C: table type and charset (MySQL), by the kernel's own scripts. @return list<array<string,mixed>> */
    private static function phaseC(array $cs): array
    {
        $out = [];
        if (($cs['engine'] ?? '') !== 'mysql') {
            return $out;
        }
        if (!empty($cs['not_innodb'])) {
            $out[] = ['id' => 'innodb', 'script' => 'bin/php/ezconvertmysqltabletype.php', 'args' => ['--newtype=InnoDB'], 'why' => count($cs['not_innodb']) . ' table(s) not InnoDB'];
        }
        if (($cs['non_utf8_tables'] ?? 0) > 0 && !in_array($cs['site_charset'] ?? 'utf-8', ['utf-8', 'utf8'], true)) {
            $out[] = ['id' => 'charset', 'script' => 'bin/php/ezconvertdbcharset.php', 'args' => [], 'why' => $cs['non_utf8_tables'] . ' table(s) not UTF-8, site charset ' . $cs['site_charset']];
        }
        return $out;
    }

    /** @param array<string,mixed> $web @return list<string> */
    private static function phpGuidance(array $web, ?int $min): array
    {
        $g = [];
        $wv = (string) ($web['version'] ?? '');
        $minS = $min !== null ? intdiv($min, 10000) . '.' . intdiv($min % 10000, 100) : '8.0';
        if ($wv !== '' && version_compare($wv, $minS, '<')) {
            $g[] = "the web server runs this site with PHP $wv; Exponential needs $minS or newer: switch the site's PHP handler when the new tree is in place"
                . (!empty($web['plesk']) ? ' (Plesk: Websites & Domains > PHP, or plesk bin site --update <domain> -php_handler_id <handler of PHP 8.x>)' : '');
        }
        $g[] = 'the site\'s own extensions cross PHP 7 and 8: xne checks every carried PHP file with php -l and loads its classes (exp:checkclasses); fix what it lists (chapter 14.9)';
        return $g;
    }

    /**
     * What the new tree takes from the old one: the CARRY paths, the site's own designs and extensions, minus caches.
     * @param list<array<string,mixed>> $ext
     * @return list<string>
     */
    public static function carryList(string $legacy, string $tree, array $ext): array
    {
        $out = [];
        foreach (self::CARRY as $c) {
            if (file_exists($legacy . '/' . $c)) {
                $out[] = $c;
            }
        }
        foreach ((array) @scandir($legacy . '/design') as $dsg) {
            $dsg = (string) $dsg;
            if ($dsg !== '' && $dsg[0] !== '.' && is_dir($legacy . '/design/' . $dsg) && !in_array($dsg, self::SHIPPED_DESIGNS, true) && !is_dir($tree . '/design/' . $dsg)) {
                $out[] = 'design/' . $dsg;
            }
        }
        foreach (LegacyExtensions::carried($ext) as $e) {
            $out[] = $e;
        }
        return $out;
    }

    /** @param array<string,mixed> $d @return list<string> */
    private static function steps(array $d): array
    {
        $s = ['lock', 'backup: database dump (verified) and a listing of the old tree'];
        $s[] = 'stage: the release ' . $d['target']['version'] . ' in a new folder next to the install';
        $s[] = 'carry over: ' . implode(', ', array_slice($d['carry'], 0, 12)) . (count($d['carry']) > 12 ? ' and ' . (count($d['carry']) - 12) . ' more' : '');
        $n = count(array_filter($d['settings'], static function ($o) {
            return $o['op'] !== 'warn';
        }));
        $s[] = "settings: $n change(s)";
        $s[] = 'libraries: the kernel\'s libraries stage (Composer)' . ($d['composer_require'] ? ' with ' . implode(', ', array_keys($d['composer_require'])) : '');
        foreach ((array) ($d['database']['phase_c'] ?? []) as $c) {
            $s[] = 'database C: ' . $c['script'] . ' (' . $c['why'] . ')';
        }
        foreach ((array) ($d['database']['chain'] ?? []) as $c) {
            if ($c['phase'] === 'B-optional') {
                continue;
            }
            $s[] = 'database ' . $c['phase'] . ': ' . $c['path'] . (!empty($c['args']) ? ' ' . implode(' ', $c['args']) : '') . (!empty($c['tolerant']) ? ' (pre-release schema: objects in place are recorded)' : '');
        }
        $s[] = 'kernel exp:upgrade: database, scripts (6.0.0 to ' . $d['target']['version'] . ')';
        $s[] = 'autoloads, caches, health in the new tree (CLI bootstrap, classes, content counts, upgrade status)';
        $s[] = $d['into'] === $d['root'] ? 'swap: the new tree in place of the old one' : 'place: the new install at ' . $d['into'];
        $s[] = 'health URLs, rotate backups';
        return $s;
    }

    /**
     * Runs a migration plan. @return array<string,mixed>
     */
    public function run(Plan $plan): array
    {
        $d = $plan->data;
        $root = (string) $d['root'];
        $res = ['ok' => false, 'from' => $d['install']['version'], 'product' => $d['product']['id'], 'to' => $d['target']['version'], 'method' => 'migrate', 'steps' => []];
        if ($d['blocked']) {
            throw XneException::refused("the migration is refused:\n  - " . implode("\n  - ", $d['blocked']));
        }
        $lock = Apply::lock($this->cfg, $root);
        $det = $plan->detect;
        $legacy = (string) $d['product']['legacy_root'];
        $owner = $det['owner'];
        $bk = new Backup($this->cfg, $root);
        $dbs = self::dbSettings($d['product']);
        $drv = Factory::driver($dbs[0]);
        $hybrid = $d['into'] !== $root;
        $into = (string) $d['into'];

        // 1. backup: the verified dump, and the listing of the old tree (it is moved aside, never written)
        $this->say('backup: dumping the ' . $drv->engine() . ' database');
        $b = $bk->create([], [], [], $drv, ['from' => $d['install']['version'], 'to' => $d['target']['version'], 'target' => $d['target'],
            'method' => 'migrate', 'owner' => $owner, 'product' => $d['product'], 'migrate' => ['state' => 'started', 'root' => $root, 'into' => $into]], $this->progress);
        $id = (string) $b['id'];
        $res['backup'] = ['id' => $id, 'dir' => $b['dir']];
        $counts = $drv->counts();
        $listing = self::listing($legacy);
        Fs::writeJson($b['dir'] . '/old-tree.json', $listing);
        $stage = dirname($into) . '/' . basename($into) . '.xne-stage-' . $id;
        $old = $root . '.xne-old-' . $id;
        $failed = dirname($into) . '/' . basename($into) . '.xne-failed-' . $id;
        $journal = new Journal($b['dir'] . '/journal.json');
        $b = $bk->setState($b, 'verified', ['migrate' => ['state' => 'backup', 'root' => $root, 'into' => $into, 'stage' => $stage, 'old' => $hybrid ? null : $old, 'failed' => $failed, 'listing' => 'old-tree.json']]);
        $res['steps'][] = 'backup ' . $id . ': database dump verified, old tree listed (' . count($listing) . ' files)';
        $dbTouched = false;
        $swapped = false;
        try {
            // 2. stage: the release, the carried files, the settings
            $journal->begin('stage');
            $this->say('stage: copying the release into ' . $stage);
            Fs::mkdir($stage);
            file_put_contents($stage . '/' . Guard::STAGE_MARKER, "xne migration $id of $root\n");
            self::copyTree($plan->target->tree(), $stage, null);
            $skip = LegacySettings::renamedFrom($d['settings']);
            foreach ($d['carry'] as $c) {
                $this->say("carry over: $c");
                if (is_dir($legacy . '/' . $c)) {
                    self::copyTree($legacy . '/' . $c, $stage . '/' . $c, static function (string $rel) use ($c, $skip): bool {
                        $p = $c . '/' . $rel;
                        foreach (self::NEVER as $n) {
                            if ($p === $n || strpos($p, $n . '/') === 0) {
                                return true;
                            }
                        }
                        // var/<site>/cache and the per-siteaccess caches
                        if (preg_match('#^var/[^/]+/(cache|autoload|log)(/|$)#', $p)) {
                            return true;
                        }
                        return in_array($p, $skip, true);
                    });
                } elseif (is_file($legacy . '/' . $c)) {
                    Fs::atomicCopy($legacy . '/' . $c, $stage . '/' . $c);
                }
            }
            $res['steps'] = array_merge($res['steps'], array_map(static function ($x) {
                return 'settings: ' . $x;
            }, LegacySettings::apply($stage, $d['settings'], $legacy, $hybrid ? $root : null)));
            if ($d['composer_require']) {
                $cj = Fs::readJson($stage . '/composer.json');
                foreach ($d['composer_require'] as $pkg => $c) {
                    if (!isset($cj['require'][$pkg])) {
                        $cj['require'][$pkg] = $c;
                    }
                }
                Fs::atomicWrite($stage . '/composer.json', \Xne\Method\ComposerMerge::encode($cj), 0644);
                $res['steps'][] = 'composer.json: ' . implode(', ', array_keys($d['composer_require'])) . ' required';
            }
            self::own($stage, $owner);
            $journal->done('stage');
            $this->checkpoint('stage');

            $k = new Kernel($stage, $this->cfg, $owner);
            // 3. libraries: Composer through the kernel
            $journal->begin('libraries');
            if ($k->bootstrapLibraries((string) \Xne\Version::base((string) $d['target']['version']))) {
                // the release ships without vendor/, and the kernel's tools start only with it
                $this->say('libraries: composer install (vendor/ for the kernel\'s tools)');
                $res['steps'][] = 'libraries: composer install --no-dev (the release has no vendor/)';
            }
            $this->say('libraries: the kernel\'s libraries stage');
            $k->upgrade(['libraries'], '', [], Kernel::supportsCodeApplied($stage) ? ['--code-applied=' . (string) $d['target']['sha']] : []);
            $res['steps'][] = 'libraries: installed';
            $journal->done('libraries');
            $this->checkpoint('libraries');

            // 4. the database: phase C, the chain, then the kernel
            $dbTouched = true;
            foreach ((array) $d['database']['phase_c'] as $c) {
                $journal->begin('C:' . $c['id']);
                $this->say('database C: ' . $c['script']);
                $r = $k->run($c['script'], $c['args']);
                if ($r['exit'] !== 0) {
                    throw new XneException($c['script'] . ' failed (exit ' . $r['exit'] . '): ' . Kernel::tail($r));
                }
                $res['steps'][] = 'database C: ' . $c['script'];
                $journal->done('C:' . $c['id']);
            }
            foreach ((array) $d['database']['chain'] as $st) {
                $key = $st['phase'] . ':' . $st['path'] . ($st['kind'] === 'sql-omitted' ? ':omitted' : '');
                if ($st['phase'] === 'B-optional') {
                    continue;
                }
                $journal->begin($key);
                $this->say('database ' . $st['phase'] . ': ' . $st['path']);
                if ($st['kind'] === 'sql' || $st['kind'] === 'cluster-sql') {
                    $cdrv = $st['kind'] === 'cluster-sql' ? self::clusterDriver($legacy, $dbs[0]) : $drv;
                    $r = LegacyChain::runFile($cdrv, $plan->target->tree() . '/' . $st['path'], $st['kind'] === 'cluster-sql' ? 'dfs' : '', (string) ($st['omit'] ?? ''), false, !empty($st['tolerant']));
                    $res['steps'][] = 'database ' . $st['phase'] . ': ' . $st['path'] . ' (' . $r['statements'] . ' statements' . ($r['already'] ? ', ' . count($r['already']) . ' in place already' : '') . ')';
                    $journal->done($key, $r);
                } elseif ($st['kind'] === 'sql-omitted') {
                    $r = LegacyChain::runFile($drv, $plan->target->tree() . '/' . $st['path'], '', (string) $st['omit'], true);
                    $res['steps'][] = 'database B: ' . $st['why'];
                    $journal->done($key, $r);
                } else {
                    $r = $k->run($st['path'], array_values((array) $st['args']));
                    $out = trim(substr($r['out'] . "\n" . $r['err'], -1500));
                    if ($r['exit'] !== 0) {
                        if ($st['mode'] === 'report') {
                            $res['warnings'][] = $st['path'] . ' (report) ended with exit ' . $r['exit'] . ': ' . Kernel::tail($r);
                        } else {
                            throw new XneException($st['path'] . ' failed (exit ' . $r['exit'] . '): ' . Kernel::tail($r));
                        }
                    }
                    if ($st['mode'] === 'report') {
                        $res['reports'][$st['path']] = $out;
                    }
                    $res['steps'][] = 'database ' . $st['phase'] . ': ' . $st['path'] . ' ' . implode(' ', (array) $st['args']);
                    $journal->done($key, ['exit' => $r['exit'], 'ms' => $r['ms']]);
                }
            }
            $this->checkpoint('chain');
            $journal->begin('kernel');
            $this->say('kernel: exp:upgrade database, scripts');
            $rep = $k->upgrade(['database', 'scripts'], '', [], Kernel::supportsCodeApplied($stage) ? ['--code-applied=' . (string) $d['target']['sha']] : []);
            $res['kernel_upgrade'] = $rep['summary'] ?? null;
            $res['steps'][] = 'kernel exp:upgrade database,scripts: ' . json_encode($rep['summary'] ?? 'done');
            $journal->done('kernel');
            $this->checkpoint('kernel');

            // 5. finish and health in the stage
            $this->say('finish: autoloads and caches');
            $k->autoloads();
            $k->clearCaches($this->cfg->list('cache_tags'));
            $k->bootstrapCheck();
            $res['health'] = self::stageHealth($k, $drv, $counts, $d);
            $res['steps'][] = 'health in the new tree passed';
            $this->checkpoint('health');

            // 6. swap (or place)
            $journal->begin('swap');
            if ($hybrid) {
                Guard::guardedPlaceStage($stage, $into);
                $res['steps'][] = "placed: the new install is $into";
            } else {
                Guard::guardedSwapIn($root, $stage, $old);
                $res['steps'][] = "swapped: the new tree is $root, the old one $old";
            }
            $swapped = true;
            $b = $bk->setState($b, 'swapped', ['migrate' => array_merge((array) $b['migrate'], ['state' => 'swapped'])]);
            $journal->done('swap');
            $this->checkpoint('swap');
            foreach ($this->cfg->list('health_url') as $u) {
                $r = \Xne\Http::get($u);
                if ($r['status'] < 200 || $r['status'] >= 400) {
                    throw new XneException("health: $u answered {$r['status']}");
                }
            }
            if ($this->cfg->get('restart') === 'auto' && !$hybrid) {
                foreach (Serve::restart($this->cfg, $root, $this->progress, []) as $x) {
                    $res['steps'][] = 'restart: ' . $x;
                }
            }
        } catch (\Throwable $e) {
            $res['error'] = $e->getMessage();
            $this->say('FAILED: ' . $e->getMessage() . ' -- rolling back');
            try {
                $rb = $this->rollback(array_merge($b, ['migrate' => array_merge((array) $b['migrate'], ['state' => $swapped ? 'swapped' : 'staged'])]), $dbTouched);
                $bk->setState($b, 'rolled-back', ['rollback' => $rb, 'error' => $e->getMessage()]);
                $res['rolled_back'] = true;
                $res['rollback'] = $rb;
            } catch (\Throwable $rbe) {
                $res['rolled_back'] = false;
                $res['rollback_error'] = $rbe->getMessage();
                $bk->setState($b, 'rollback-failed', ['rollback_error' => $rbe->getMessage()]);
            }
            flock($lock, LOCK_UN);
            return $res;
        }
        $bk->setState($b, 'applied', ['to_version' => $d['target']['version'], 'migrate' => array_merge((array) $b['migrate'], ['state' => 'applied'])]);
        $res['rotated'] = $bk->rotate($this->cfg->int('backup_keep'), $id);
        $res['ok'] = true;
        $res['old_tree'] = $hybrid ? $root . ' (unchanged)' : $old;
        if ($hybrid) {
            $res['next'] = 'switch the web server\'s document root of the site to ' . $into . ' (rewrite rules: chapter 8); the old project ' . $root . ' is unchanged';
        }
        flock($lock, LOCK_UN);
        return $res;
    }

    /**
     * Rolls a migration back: the database from the dump (when a step wrote it), the old tree in place again, the new
     * tree kept as <into>.xne-failed-<id>. @param array<string,mixed> $b the backup @return array<string,mixed>
     */
    public function rollback(array $b, bool $withDb = true, bool $dryRun = false): array
    {
        Backup::verify($b);
        $m = (array) $b['migrate'];
        $root = (string) $m['root'];
        $into = (string) $m['into'];
        $hybrid = $into !== $root;
        $done = ['files' => null, 'database' => false];
        $state = (string) ($m['state'] ?? '');
        if ($dryRun) {
            $done['would'] = [$withDb && !empty($b['db']) ? 'restore the database from ' . $b['db']['file'] : 'leave the database',
                $state === 'swapped' || $state === 'applied' ? ($hybrid ? "move $into aside to " . $m['failed'] : "put the old tree " . $m['old'] . " back at $root, the migrated one to " . $m['failed']) : 'park the stage ' . $m['stage'] . ' as ' . $m['failed']];
            return $done;
        }
        if ($withDb && !empty($b['db'])) {
            // the old tree's settings: in place, or next to it after the swap (the same database either way)
            $prod = (array) ($b['product'] ?? []);
            $prod['legacy_root'] = $hybrid ? $root . '/' . Product::LEGACY_DIR : (($state === 'swapped' || $state === 'applied') ? (string) $m['old'] : $root);
            $prod['root'] = $root;
            $settings = self::dbSettings($prod)[0] ?? null;
            if ($settings === null) {
                throw new XneException('no database settings to restore into');
            }
            $drv = Factory::driver($settings);
            $drv->setSwapRestore(strtolower($this->cfg->get('db_restore')) !== 'inplace');
            $this->say('rollback: restoring the ' . $drv->engine() . ' database');
            $drv->restore((string) $b['dir'] . '/' . $b['db']['file']);
            $after = $drv->counts();
            foreach ((array) $b['db']['tables'] as $t => $c) {
                if (($after[$t] ?? -1) !== (int) $c) {
                    throw new XneException("after the restore $t has " . ($after[$t] ?? 'no') . " rows, $c expected");
                }
            }
            $done['database'] = true;
            $done['database_method'] = $drv->restoreMethod();
        }
        if ($state === 'swapped' || $state === 'applied') {
            if ($hybrid) {
                Guard::guardedUnplace($into, (string) $m['failed']);
                $done['files'] = "the new install moved aside to {$m['failed']}; the hybrid project was never changed";
            } else {
                Guard::guardedSwapBack($root, (string) $m['old'], (string) $m['failed']);
                $done['files'] = "the old tree is back at $root; the migrated one is {$m['failed']}";
            }
        } elseif (is_dir((string) $m['stage'])) {
            Guard::guardedParkStage((string) $m['stage'], (string) $m['failed']);
            $done['files'] = "the old tree was never changed; the stage is kept as {$m['failed']}";
        } else {
            $done['files'] = 'the old tree was never changed';
        }
        // the old tree as it was: every file of the listing, same size and checksum
        $check = $hybrid ? $root . '/' . Product::LEGACY_DIR : $root;
        $listing = Fs::readJson((string) $b['dir'] . '/old-tree.json');
        $now = self::listing($check);
        if ($now !== $listing) {
            throw new XneException('the old tree differs from its listing after the rollback (' . count(array_diff_assoc($listing, $now)) . ' file(s))');
        }
        $done['verified'] = count($listing) . ' file(s) of the old tree equal to the listing';
        return $done;
    }

    /**
     * Every file of a tree outside its caches: path => size:sha256 (links: link:target). The proof that the old tree
     * comes back byte for byte. @return array<string,string>
     */
    public static function listing(string $root): array
    {
        $out = [];
        foreach (Fs::walk($root, static function (string $r, bool $isDir) {
            return $isDir && (preg_match('#^var/([^/]+/)?(cache|autoload|log)$#', $r) || $r === '.git');
        }) as $p) {
            $a = $root . '/' . $p;
            $out[$p] = is_link($a) ? 'link:' . (string) readlink($a) : filesize($a) . ':' . hash_file('sha256', $a);
        }
        return $out;
    }

    /**
     * Copies $src into $dst, following links (a settings or design folder linked in from elsewhere is carried by
     * content, as "cp -L" would). $skip(rel) leaves a path out.
     */
    public static function copyTree(string $src, string $dst, ?callable $skip): int
    {
        $n = 0;
        $seen = [];
        $stack = [''];
        Fs::mkdir($dst);
        while ($stack) {
            $rel = array_pop($stack);
            $abs = $rel === '' ? $src : $src . '/' . $rel;
            $real = realpath($abs);
            if ($real === false || isset($seen[$real])) {
                continue;
            }
            $seen[$real] = true;
            foreach ((array) @scandir($abs) as $e) {
                $e = (string) $e;
                if ($e === '.' || $e === '..' || $e === '') {
                    continue;
                }
                $r = $rel === '' ? $e : $rel . '/' . $e;
                if ($skip !== null && $skip($r)) {
                    continue;
                }
                $a = $src . '/' . $r;
                if (is_dir($a)) {
                    Fs::mkdir($dst . '/' . $r);
                    $stack[] = $r;
                } elseif (is_file($a)) {
                    Fs::atomicCopy($a, $dst . '/' . $r, fileperms($a) & 0777);
                    $n++;
                }
            }
        }
        return $n;
    }

    /** Gives the new tree to the install's owner (xne runs as root; the kernel's tools run as the owner). */
    private static function own(string $dir, array $owner): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0 || (int) $owner['uid'] === 0) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        @chown($dir, (int) $owner['uid']);
        @chgrp($dir, (int) $owner['gid']);
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if ($f->isLink()) {
                @lchown($f->getPathname(), (int) $owner['uid']);
                @lchgrp($f->getPathname(), (int) $owner['gid']);
            } else {
                @chown($f->getPathname(), (int) $owner['uid']);
                @chgrp($f->getPathname(), (int) $owner['gid']);
            }
        }
    }

    /** The DFS metadata database (file.ini [eZDFSClusteringSettings]), or the site's when it names none. */
    private static function clusterDriver(string $legacy, array $site): Driver
    {
        $f = \Xne\Ini::load(array_merge([$legacy . '/settings/file.ini'], \Xne\Ini::candidates($legacy . '/settings/override', 'file.ini')));
        $name = (string) $f->get('eZDFSClusteringSettings', 'DBName', '');
        if ($name === '' || $name === $site['database']) {
            return Factory::driver($site);
        }
        $s = $site;
        $s['database'] = $name;
        foreach (['DBHost' => 'server', 'DBPort' => 'port', 'DBUser' => 'user', 'DBPassword' => 'password'] as $k => $v) {
            $x = (string) $f->get('eZDFSClusteringSettings', $k, '');
            if ($x !== '') {
                $s[$v] = $k === 'DBPort' ? (int) $x : $x;
            }
        }
        return Factory::driver($s);
    }

    /**
     * Health of the new tree before it is swapped in: content counts equal to before (objects, nodes, users), the
     * version row of 6.0.15 or newer, the kernel's upgrade status with nothing pending.
     * @param array<string,int> $before @param array<string,mixed> $d @return array<string,mixed>
     */
    private static function stageHealth(Kernel $k, Driver $drv, array $before, array $d): array
    {
        $after = $drv->counts();
        $h = ['counts' => []];
        foreach (['ezcontentobject', 'ezcontentobject_tree', 'ezuser', 'ezcontentclass'] as $t) {
            $h['counts'][$t] = [$before[$t] ?? null, $after[$t] ?? null];
            if (($before[$t] ?? null) !== ($after[$t] ?? null)) {
                throw new XneException("health: $t had " . ($before[$t] ?? 'no') . ' rows before the migration and has ' . ($after[$t] ?? 'no') . ' now');
            }
        }
        $v = (string) $drv->siteVersion();
        $h['site_version'] = $v;
        if (Version::compare(Version::base($v), '6.0.15') < 0) {
            throw new XneException("health: the database records $v after the kernel's upgrade, 6.0.15 or newer expected");
        }
        $pend = $k->pendingStages(['database', 'scripts']);
        $h['pending'] = $pend;
        if ($pend !== null && array_sum($pend) > 0) {
            throw new XneException('health: the kernel still reports pending steps: ' . json_encode($pend));
        }
        $r = $k->run('bin/php/console', ['exp:checkclasses'], false);
        $h['checkclasses'] = ['exit' => $r['exit'], 'tail' => Kernel::tail($r)];
        return $h;
    }
}

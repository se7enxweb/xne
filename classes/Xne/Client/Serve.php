<?php
declare(strict_types=1);

namespace Xne\Client;

use Xne\Config;
use Xne\Proc;
use Xne\XneException;

/**
 * restart=auto: after the files, the database and the caches, the processes that serve the install pick up the new
 * code without a dropped request:
 *   - every Plesk PHP-FPM master whose pool serves the install (a vhost whose document root is the install, or a vcc
 *     Velocity site of it: Apache answers through that pool whenever vcc falls back) gets a graceful
 *     "systemctl reload plesk-php<NN>-fpm" (opcache emptied, running requests finish);
 *   - every vcc site serving the install gets "vcc restart <site>", which waits until the new instance answers and
 *     warms its public pages (vcc's front sends requests to Apache while the instance restarts).
 * A reload or restart that fails fails the upgrade (and so rolls it back).
 */
final class Serve
{
    /**
     * The Plesk sites (vcc) and PHP-FPM services that serve $root.
     * @return array{vcc: list<string>, fpm: array<string, list<string>>}
     */
    public static function targets(string $root): array
    {
        $vcc = [];
        $domains = [];
        foreach (Kernel::$webPaths['velocity'] as $dir) {
            foreach (glob($dir . '/vcc-*.conf') ?: [] as $f) {
                $text = (string) @file_get_contents($f);
                preg_match_all('/"[^"]+"\s*:\s*\{\s*"root"\s*:\s*"([^"]+)"/', $text, $roots);
                $match = false;
                foreach ($roots[1] as $r) {
                    $r = (string) json_decode('"' . $r . '"');
                    if (rtrim($r, '/') === rtrim($root, '/') || realpath($r) === realpath($root)) {
                        $match = true;
                    }
                }
                if (!$match || !preg_match('/"_sites"\s*:\s*\[([^\]]*)\]/', $text, $m)) {
                    continue;
                }
                preg_match_all('/"([^"]+)"/', $m[1], $sites);
                foreach ($sites[1] as $s) {
                    $vcc[$s] = true;
                    $domains[$s] = true;
                }
            }
        }
        foreach (Kernel::pleskPhps($root) as $list) {
            foreach ($list as $label) {
                $domains[(string) strtok($label, ' ')] = true;
            }
        }
        $fpm = [];
        foreach (array_keys($domains) as $d) {
            foreach (glob(Kernel::$webPaths['plesk_php'] . '/*/etc/php-fpm.d/' . $d . '.conf') ?: [] as $pool) {
                $v = basename(dirname($pool, 3));
                if (preg_match('/^(\d+)\.(\d+)$/', $v, $m)) {
                    $fpm['plesk-php' . $m[1] . $m[2] . '-fpm'][] = $d;
                }
            }
        }
        ksort($fpm);
        return ['vcc' => array_keys($vcc), 'fpm' => $fpm];
    }

    private static function vccBin(Config $cfg): string
    {
        return $cfg->get('vcc_cmd') !== '' ? $cfg->get('vcc_cmd') : (Proc::which('vcc') ?? (is_file('/usr/local/sbin/vcc') ? '/usr/local/sbin/vcc' : ''));
    }

    /**
     * Before the files change: every vcc site of the install is sent to Apache ("vcc fallback <site>", the instance
     * kept warm), so no persistent Velocity worker mixes classes of the old and the new tree while the upgrade runs
     * (doc/upgrade-guide.md, "After the upgrade" 4). PHP-FPM loads the files per request. restart() returns them.
     * @return array{held: list<string>, steps: list<string>}
     */
    public static function hold(Config $cfg, string $root, ?callable $progress = null): array
    {
        $out = ['held' => [], 'steps' => []];
        $vcc = self::vccBin($cfg);
        foreach (self::targets($root)['vcc'] as $site) {
            if ($vcc === '') {
                throw new XneException("hold: $site is served by vcc, but vcc is not installed here");
            }
            if ($progress) {
                $progress("hold: vcc fallback $site (Apache serves it while the files change)");
            }
            $r = Proc::run([$vcc, 'fallback', $site], null, null, 300);
            if ($r['exit'] !== 0) {
                throw new XneException("hold: vcc fallback $site failed: " . trim(substr($r['err'] . ' ' . $r['out'], -400)));
            }
            $out['held'][] = $site;
            $out['steps'][] = "vcc fallback $site";
        }
        return $out;
    }

    /**
     * Reloads and restarts what serves $root. A site held by hold() is restarted and returned to vcc ("vcc enable");
     * when its restart is refused (the last-server rule) or it does not answer, it stays on Apache, which serves the
     * new tree, and the step says so: a warning, never a failure. A site that was not held must restart.
     * @param list<string> $held @return list<string> the steps done
     */
    public static function restart(Config $cfg, string $root, ?callable $progress = null, array $held = []): array
    {
        $t = self::targets($root);
        $steps = [];
        $systemctl = $cfg->get('systemctl_cmd') !== '' ? $cfg->get('systemctl_cmd') : 'systemctl';
        foreach ($t['fpm'] as $svc => $domains) {
            if ($progress) {
                $progress("restart: reload $svc (" . implode(', ', $domains) . ')');
            }
            $r = Proc::run([$systemctl, 'reload', $svc], null, null, 300);
            if ($r['exit'] !== 0) {
                throw new XneException("restart: systemctl reload $svc failed: " . trim($r['err'] . ' ' . $r['out']));
            }
            $steps[] = "$svc reloaded";
        }
        $vccBin = self::vccBin($cfg);
        $held = array_flip($held);
        foreach ($t['vcc'] as $site) {
            if ($vccBin === '') {
                throw new XneException("restart: $site is served by vcc, but vcc is not installed here");
            }
            if ($progress) {
                $progress("restart: vcc restart $site");
            }
            $r = Proc::run([$vccBin, 'restart', $site], null, null, 900);
            if ($r['exit'] !== 0) {
                $why = trim(substr($r['err'] . ' ' . $r['out'], -300));
                if (!isset($held[$site])) {
                    throw new XneException("restart: vcc restart $site failed: $why");
                }
                $steps[] = "WARNING: vcc restart $site refused or failed, the site stays on Apache (PHP-FPM serves the new tree): $why; return it with: vcc restart $site && vcc enable $site";
                continue;
            }
            $steps[] = "vcc restart $site";
            if (isset($held[$site])) {
                // vcc enable converges every vcc site of the node: on a loaded node it took over ten minutes (web,
                // 2026-12-04, load 25-30), and the first run's 600 s limit cut it off without a word
                $e = Proc::run([$vccBin, 'enable', $site], null, null, 2700);
                $why = !empty($e['timeout']) ? 'no answer within 2700 s' : trim(substr($e['err'] . ' ' . $e['out'], -300));
                $steps[] = $e['exit'] === 0 && empty($e['timeout']) ? "vcc enable $site (back on its restarted instance)"
                    : "WARNING: vcc enable $site failed, the site stays on Apache: " . ($why !== '' ? $why : 'exit ' . $e['exit']) . "; return it with: vcc enable $site";
            }
        }
        if ($steps === []) {
            $steps[] = 'nothing serves the install through Plesk PHP-FPM or vcc here';
        }
        return $steps;
    }
}

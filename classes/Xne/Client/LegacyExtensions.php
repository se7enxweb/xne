<?php
declare(strict_types=1);

namespace Xne\Client;

use Xne\Fs;
use Xne\Ini;

/**
 * LegacyExtensions: what becomes of each extension of an old install in the migrated one (doc/legacy-upgrades.md,
 * section 4), from the official status list (data/legacy-extensions.json) and the target release itself:
 *
 *  kernel    the target ships it in its own tree (ezjscore, ezoe, ezformtoken): not carried
 *  default   the target's composer.json requires its package: installed by the release, not carried
 *  replace   renamed or superseded: the replacement is required / activated, the old name leaves ActiveExtensions
 *  package   an official package (Supported, Approved, Community): required through Composer instead of the old folder
 *  remove    retired without a successor (ez_network): leaves ActiveExtensions, stays in the old tree
 *  carry     not known (the site's own): the folder is carried over and checked with the target's PHP
 */
final class LegacyExtensions
{
    /** @var array<string,array<string,mixed>>|null */
    private static $map;

    /** @return array<string,array<string,mixed>> */
    public static function map(): array
    {
        if (self::$map === null) {
            $f = dirname(__DIR__, 3) . '/data/legacy-extensions.json';
            $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
            self::$map = is_array($j) ? (array) ($j['extensions'] ?? []) : [];
        }
        return self::$map;
    }

    /**
     * @param string $legacyRoot the old tree (its extension/ folder and settings)
     * @param string $tree the target release
     * @return list<array<string,mixed>>
     */
    public static function classify(string $legacyRoot, string $tree): array
    {
        $site = Ini::load(array_merge([$legacyRoot . '/settings/site.ini'], Ini::candidates($legacyRoot . '/settings/override', 'site.ini')));
        $active = array_map('strval', (array) $site->get('ExtensionSettings', 'ActiveExtensions', []));
        $access = array_map('strval', (array) $site->get('ExtensionSettings', 'ActiveAccessExtensions', []));
        $require = [];
        if (is_file($tree . '/composer.json')) {
            $j = json_decode((string) file_get_contents($tree . '/composer.json'), true);
            $require = is_array($j) ? (array) ($j['require'] ?? []) : [];
        }
        $names = [];
        foreach ((array) @scandir($legacyRoot . '/extension') as $e) {
            $e = (string) $e;
            if ($e !== '' && $e[0] !== '.' && is_dir($legacyRoot . '/extension/' . $e)) {
                $names[$e] = true;
            }
        }
        foreach (array_merge($active, $access) as $e) {
            $names[$e] = true;
        }
        $map = self::map();
        $out = [];
        foreach (array_keys($names) as $name) {
            $name = (string) $name;
            $m = $map[$name] ?? null;
            $pkg = is_array($m) ? (string) ($m['package'] ?? '') : '';
            $r = ['name' => $name, 'active' => in_array($name, $active, true) || in_array($name, $access, true),
                'present' => is_dir($legacyRoot . '/extension/' . $name), 'package' => $pkg !== '' ? $pkg : null,
                'status' => is_array($m) ? ($m['status'] ?? null) : null];
            $action = is_array($m) ? (string) ($m['action'] ?? '') : '';
            if (is_dir($tree . '/extension/' . $name) || $action === 'kernel') {
                $r['action'] = 'kernel';
            } elseif ($action === 'remove') {
                $r['action'] = 'remove';
                $r['note'] = (string) ($m['note'] ?? 'retired without a successor');
            } elseif ($pkg !== '' && isset($require[$pkg]) && $action !== 'replace') {
                $r['action'] = 'default';
                if (!empty($m['replaced_by']) && ($m['status'] ?? '') === 'deprecated') {
                    $r['note'] = 'deprecated, still installed by the release; its successor is ' . $m['replaced_by'];
                }
            } elseif ($action === 'replace' || (($m['status'] ?? '') === 'deprecated' && !empty($m['replaced_by']))) {
                $r['action'] = 'replace';
                $r['replaced_by'] = (string) $m['replaced_by'];
                $succ = self::successor((string) $m['replaced_by'], $map);
                $r['successor_extension'] = $succ['extension'];
                $r['successor_package'] = $succ['package'];
                $r['note'] = (string) ($m['note'] ?? 'superseded');
            } elseif ($pkg !== '' && in_array($m['status'] ?? '', ['supported', 'approved', 'community'], true)) {
                $r['action'] = 'package';
            } elseif ($pkg !== '' && ($m['status'] ?? '') === 'deprecated') {
                // deprecated without a successor (decided so): its last package keeps the site's feature
                $r['action'] = 'package';
                $r['note'] = 'deprecated without a successor; its last package is installed';
            } else {
                $r['action'] = $r['present'] ? 'carry' : 'missing';
            }
            $out[] = $r;
        }
        usort($out, static function ($a, $b) {
            return strcmp($a['name'], $b['name']);
        });
        return $out;
    }

    /**
     * "se7enxweb/expqueue" -> extension expqueue, package se7enxweb/expqueue; "expimageeditor (kernel)" -> extension
     * expimageeditor, no package; "kernel" / "-" -> nothing to activate.
     * @param array<string,array<string,mixed>> $map
     * @return array{extension: ?string, package: ?string}
     */
    public static function successor(string $by, array $map): array
    {
        $by = trim($by);
        if (preg_match('#^[a-z0-9_.-]+/([a-z0-9_.-]+)$#i', $by, $m)) {
            $ext = str_replace('-', '_', strtolower($m[1]));
            foreach ($map as $folder => $e) {
                if (($e['package'] ?? '') === $by) {
                    $ext = (string) $folder;
                    break;
                }
            }
            return ['extension' => $ext, 'package' => $by];
        }
        if (preg_match('/^([a-z0-9_]+)(?: \(kernel\))?$/i', $by, $m) && !in_array(strtolower($m[1]), ['kernel', '-'], true)) {
            return ['extension' => $m[1], 'package' => null];
        }
        return ['extension' => null, 'package' => null];
    }

    /**
     * The site's new ActiveExtensions list: removed and replaced names out, successors in at the same place, the
     * order otherwise kept (it decides which extension's settings and templates win).
     * @param list<string> $list @param list<array<string,mixed>> $classified
     * @return list<string>
     */
    public static function activeList(array $list, array $classified): array
    {
        $by = [];
        foreach ($classified as $c) {
            $by[$c['name']] = $c;
        }
        $out = [];
        foreach ($list as $e) {
            $c = $by[$e] ?? null;
            if ($c !== null && in_array($c['action'], ['remove', 'missing'], true)) {
                continue;
            }
            if ($c !== null && $c['action'] === 'replace') {
                $s = $c['successor_extension'] ?? null;
                if ($s !== null && !in_array($s, $out, true) && !in_array($s, $list, true)) {
                    $out[] = $s;
                }
                continue;
            }
            if (!in_array($e, $out, true)) {
                $out[] = $e;
            }
        }
        return $out;
    }

    /** The packages the migrated install requires on top of the release's: [package => constraint]. @param list<array<string,mixed>> $classified */
    public static function requires(array $classified): array
    {
        $out = [];
        foreach ($classified as $c) {
            if ($c['action'] === 'package' && $c['package'] !== null && $c['active']) {
                $out[(string) $c['package']] = '*';
            } elseif ($c['action'] === 'replace' && !empty($c['successor_package']) && $c['active']) {
                $out[(string) $c['successor_package']] = '*';
            }
        }
        ksort($out);
        return $out;
    }

    /** The folders carried over as they are. @param list<array<string,mixed>> $classified @return list<string> */
    public static function carried(array $classified): array
    {
        $out = [];
        foreach ($classified as $c) {
            if ($c['action'] === 'carry') {
                $out[] = 'extension/' . $c['name'];
            }
        }
        return $out;
    }

    /** True when $dir is an extension folder of the old tree (and a real folder or a link to one). */
    public static function exists(string $legacyRoot, string $name): bool
    {
        return Fs::safeRel('extension/' . $name) && is_dir($legacyRoot . '/extension/' . $name);
    }
}

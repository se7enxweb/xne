<?php
declare(strict_types=1);

namespace Xne\Client;

use Xne\Version;
use Xne\XneException;

/**
 * Product: which product and layout an install is, read from its tree only (doc/legacy-upgrades.md, section 1).
 *
 *  - exponential        Exponential 6.x (lib/version.php major 6)
 *  - ezpublish4         the historical eZ Publish 3.10 and 4.0 to 4.7 legacy tree
 *  - ezpublish-cp       a Community Project build (2011 to 2014) used without Symfony
 *  - ezpublish5-legacy  the 5.0 to 5.4 legacy tree used on its own, and the 5.90 line (2015.01, 2017.x)
 *  - ezpublish5-hybrid  a Symfony project (ezpublish/ or app/) with ezpublish_legacy/ inside
 *
 * The database's version row decides the SQL chain (LegacyChain); this decides the layout and the method.
 */
final class Product
{
    public const EXPONENTIAL = 'exponential';
    public const EZ4 = 'ezpublish4';
    public const CP = 'ezpublish-cp';
    public const EZ5_LEGACY = 'ezpublish5-legacy';
    public const EZ5_HYBRID = 'ezpublish5-hybrid';

    private const NAMES = [
        self::EXPONENTIAL => 'Exponential',
        self::EZ4 => 'eZ Publish 4.x',
        self::CP => 'eZ Publish Community Project',
        self::EZ5_LEGACY => 'eZ Publish 5.x (legacy only)',
        self::EZ5_HYBRID => 'eZ Publish 5.x (Symfony + legacy)',
    ];

    /** The legacy tree of a hybrid project, relative to the project root. */
    public const LEGACY_DIR = 'ezpublish_legacy';

    public static function name(string $id): string
    {
        return self::NAMES[$id] ?? $id;
    }

    /** True for the products that are migrated into a new tree (every one but Exponential). */
    public static function migrates(string $id): bool
    {
        return $id !== self::EXPONENTIAL;
    }

    /**
     * Finds the install at $start (or above it) for every product: an Exponential / legacy root, or a hybrid project
     * root, or the ezpublish_legacy/ of one. @return array{root: string, legacy_root: string, project_root: ?string}
     */
    public static function findRoots(string $start): array
    {
        $d = realpath($start);
        if ($d === false) {
            throw XneException::usage("no such folder: $start");
        }
        while (true) {
            if (self::isHybridProject($d)) {
                return ['root' => $d, 'legacy_root' => $d . '/' . self::LEGACY_DIR, 'project_root' => $d];
            }
            if (self::isLegacyTree($d)) {
                $p = dirname($d);
                if (basename($d) === self::LEGACY_DIR && self::isHybridProject($p)) {
                    // the same legacy_root as from the project root (realpath() joins with \ on Windows)
                    return ['root' => $p, 'legacy_root' => $p . '/' . self::LEGACY_DIR, 'project_root' => $p];
                }
                return ['root' => $d, 'legacy_root' => $d, 'project_root' => null];
            }
            $p = dirname($d);
            if ($p === $d) {
                throw XneException::usage("no Exponential or eZ Publish install at or above $start (looked for lib/version.php, kernel/, settings/, or a project with ezpublish_legacy/)");
            }
            $d = $p;
        }
    }

    public static function isLegacyTree(string $d): bool
    {
        return is_file($d . '/lib/version.php') && is_dir($d . '/kernel') && is_dir($d . '/settings');
    }

    /** A Symfony project of the 5.x era (or a later legacy bridge) with the legacy tree inside. */
    public static function isHybridProject(string $d): bool
    {
        if (!self::isLegacyTree($d . '/' . self::LEGACY_DIR)) {
            return false;
        }
        foreach (['ezpublish/EzPublishKernel.php', 'ezpublish/config/ezpublish.yml', 'ezpublish/console', 'app/AppKernel.php', 'app/console', 'bin/console'] as $m) {
            if (is_file($d . '/' . $m)) {
                return true;
            }
        }
        return self::composerHybrid($d);
    }

    private static function composerHybrid(string $d): bool
    {
        $j = is_file($d . '/composer.json') ? json_decode((string) file_get_contents($d . '/composer.json'), true) : null;
        if (!is_array($j)) {
            return false;
        }
        $req = array_merge((array) ($j['require'] ?? []), (array) ($j['require-dev'] ?? []));
        return isset($req['ezsystems/ezpublish-kernel']) || isset($req['ezsystems/ezpublish-legacy']) || isset($j['extra']['symfony-app-dir']);
    }

    /**
     * The constants of lib/version.php: class constants (4.0 and later) or the EZ_SDK_ defines (3.x).
     * @return array{major: ?string, minor: ?string, release: ?string, state: string, alias: string, edition: string}
     */
    public static function versionFile(string $legacyRoot): array
    {
        $src = is_file($legacyRoot . '/lib/version.php') ? (string) file_get_contents($legacyRoot . '/lib/version.php') : '';
        $get = static function (string $c) use ($src): ?string {
            if (preg_match('/const\s+' . $c . '\s*=\s*([^;]+);/', $src, $m)
                || preg_match('/define\s*\(\s*[\'"]EZ_SDK_' . $c . '[\'"]\s*,\s*([^)]+)\)/', $src, $m)) {
                $v = trim($m[1], " \t'\"");
                return $v;
            }
            return null;
        };
        $state = (string) $get('VERSION_STATE');
        return [
            'major' => $get('VERSION_MAJOR'),
            'minor' => $get('VERSION_MINOR'),
            'release' => $get('VERSION_RELEASE'),
            'state' => in_array($state, ['false', 'stable'], true) ? '' : $state,
            'alias' => (string) $get('VERSION_ALIAS'),
            'edition' => (string) $get('EDITION'),
        ];
    }

    /**
     * The product of an install. $siteVersion is the database's ezsite_data version when known: it gives the real
     * schema line of a Community Project build, whose lib/version.php says 5.0.0alpha1 or a year.
     * @return array<string,mixed>
     */
    public static function detect(string $start, ?string $siteVersion = null): array
    {
        $r = self::findRoots($start);
        $vf = self::versionFile($r['legacy_root']);
        if ($vf['major'] === null || $vf['minor'] === null || !ctype_digit($vf['major']) || !ctype_digit($vf['minor'])) {
            throw XneException::usage($r['legacy_root'] . '/lib/version.php names no version');
        }
        $major = (int) $vf['major'];
        $minor = (int) $vf['minor'];
        $release = ctype_digit((string) $vf['release']) ? (int) $vf['release'] : 0;
        $declared = "$major.$minor.$release" . $vf['state'];
        $evidence = ['lib/version.php: ' . $declared . ($vf['alias'] !== '' ? ' (alias ' . $vf['alias'] . ')' : '') . ($vf['edition'] !== '' ? ', edition ' . $vf['edition'] : '')];
        $cp = stripos($vf['edition'], 'community') !== false;

        // the line: what the release really was. A CP build names a year (2014.11) or 5.0.0alpha1; its alias
        // names the line (5.4). The 5.90 line names 5.90 (2015.01) or the bridge's year alias (2017.12).
        $line = "$major.$minor";
        if ($major >= 2011) {
            $cp = true;
            $line = preg_match('/^\d+\.\d+$/', $vf['alias']) && (int) $vf['alias'] < 2000 ? $vf['alias'] : '5.4';
        } elseif ($major === 5 && $minor < 90 && $vf['state'] !== '' && stripos($vf['state'], 'alpha') !== false && $release === 0) {
            // 2011.9 to 2013.x builds: 5.0.0alpha1 / 5.1.0alpha1 with no stable 5.x release behind them
            $cp = $cp || $vf['edition'] === '' || stripos($vf['edition'], 'community') !== false;
        }
        $siteLine = $siteVersion !== null && Version::valid($siteVersion) ? Version::line($siteVersion) : null;
        if ($siteLine !== null) {
            $evidence[] = 'database ezsite_data: ' . $siteVersion;
        }

        if ($r['project_root'] !== null) {
            $id = self::EZ5_HYBRID;
            $evidence[] = 'Symfony project with ' . self::LEGACY_DIR . '/: ' . implode(', ', self::hybridMarkers($r['project_root']));
        } elseif ($major === 6) {
            $id = self::EXPONENTIAL;
        } elseif ($major >= 7 && $major < 2000) {
            throw XneException::usage("lib/version.php says $declared: a newer line than xne knows");
        } elseif ($major === 3 && $minor < 10) {
            throw XneException::refused("eZ Publish $declared cannot be upgraded to Exponential 6 directly: bring the site to 3.10 with the old 3.10 release first (the 3.x update scripts are not in Exponential), then run xne again");
        } elseif ($major === 3 || $major === 4) {
            $id = $cp ? self::CP : self::EZ4;
        } elseif ($cp) {
            $id = self::CP;
        } else {
            $id = self::EZ5_LEGACY;
        }
        if ($major === 5 && $minor === 90 && $vf['alias'] !== '') {
            $line = '5.90';
        }
        return [
            'id' => $id,
            'name' => self::name($id),
            'declared' => $declared,
            'line' => $line,
            'schema_line' => $siteLine,
            'alias' => $vf['alias'],
            'edition' => $vf['edition'],
            'community' => $cp,
            'method' => self::migrates($id) ? 'migrate' : null,
            'root' => $r['root'],
            'legacy_root' => $r['legacy_root'],
            'project_root' => $r['project_root'],
            'evidence' => $evidence,
        ];
    }

    /** @return list<string> */
    private static function hybridMarkers(string $p): array
    {
        $out = [];
        foreach (['ezpublish/EzPublishKernel.php', 'ezpublish/config/ezpublish.yml', 'ezpublish/console', 'app/AppKernel.php', 'app/console', 'bin/console', 'composer.json'] as $m) {
            if (is_file($p . '/' . $m) && ($m !== 'composer.json' || self::composerHybrid($p))) {
                $out[] = $m;
            }
        }
        return $out;
    }
}

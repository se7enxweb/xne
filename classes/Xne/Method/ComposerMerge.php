<?php
declare(strict_types=1);

namespace Xne\Method;

use Xne\Fs;

/**
 * An install whose libraries Composer manages (vendor/composer/installed.json): what belongs to Composer, and the
 * install's composer.json brought to the release's.
 *
 * Composer's folders (vendor/, every package's install path, the extension folders the legacy installer places)
 * are never written or retired by the file patch: they follow composer.lock, through the kernel's libraries stage.
 * Releases moved extensions out of the kernel repository into packages (6.0.15: ezwebin, sevenx_themes_simple,
 * swark ...); an install's own share/filelist.md5 still lists their files, so a file patch would retire them.
 *
 * composer.json of such an install is the kernel's own file (name se7enxweb/exponential). The release's file is
 * taken, with the install's extension packages the release no longer requires kept, at ">=" their locked version
 * (a release that drops an extension must not uninstall one the site uses; the release's own packages may require
 * a newer one: exponential-php-floor 1.3 requires ezodf ~7.0 where the site had ~6.0). Every other installed package
 * the site requires and the release does not list is kept too, whatever its vendor, with the site's own constraint
 * and at its locked version (a payment library such as stripe/stripe-php: dropping it would uninstall what the site
 * runs on). A site requirement goes only when the release marks it as removed (its "replace", its
 * extra.xne.removed[]), when it is a kernel library releases replaced (RETIRED_KERNEL_LIBRARIES: zetacomponents by
 * expcomponents), when the person names it with --drop, or when it was never installed (not in composer.lock).
 * The packages to update are the root requirements (require and require-dev) except the kept libraries: the
 * release's set is resolved as a whole, a partial update keeps older locked versions the release's packages no
 * longer accept.
 */
final class ComposerMerge
{
    /**
     * Package types the legacy installer places into extension/<name>. exponential-extension is the type extensions
     * move to (se7enxweb/exponential-legacy-installer 2.2.6 on): ezwt 6.0.19 and syndication 1.3.21 carry it, and an
     * xne that did not know it left their folders out of the backup and out of the rollback.
     */
    public const EXTENSION_TYPES = ['exponential-extension', 'ezpublish-legacy-extension', 'exponential-legacy-extension', 'ezpublish-legacy-extension-installer'];

    /** The extra keys that name the extension folder, in the installer's order of precedence. */
    public const EXTENSION_NAME_KEYS = ['exponential-extension-name', 'ezpublish-legacy-extension-name', 'installer-name'];

    public static function managed(string $root): bool
    {
        return is_file($root . '/composer.json') && is_file($root . '/vendor/composer/installed.json');
    }

    /**
     * The paths Composer owns, relative to the install: vendor, composer.json, composer.lock, each installed
     * package's install path inside the install, and the extension folder of each extension package composer.lock
     * names. Empty when Composer does not manage the install.
     * @return list<string>
     */
    public static function packagePaths(string $root): array
    {
        if (!self::managed($root)) {
            return [];
        }
        $paths = ['vendor', 'composer.json', 'composer.lock'];
        $j = json_decode((string) file_get_contents($root . '/vendor/composer/installed.json'), true);
        $pk = is_array($j) && isset($j['packages']) ? $j['packages'] : (is_array($j) ? $j : []);
        foreach ((array) $pk as $p) {
            $ip = (string) ($p['install-path'] ?? '');
            if ($ip === '') {
                continue;
            }
            $rel = self::normalise('vendor/composer/' . $ip);
            if ($rel !== null && $rel !== '' && strncmp($rel, 'vendor/', 7) !== 0 && Fs::safeRel($rel)) {
                $paths[] = $rel;
            }
        }
        foreach (self::lockPackages($root . '/composer.lock') as $p) {
            $dir = self::extensionFolder($p);
            if ($dir !== null) {
                $paths[] = 'extension/' . $dir;
            }
        }
        return array_values(array_unique($paths));
    }

    /** True when $path is one of $prefixes or inside one. @param list<string> $prefixes */
    public static function under(string $path, array $prefixes): bool
    {
        foreach ($prefixes as $x) {
            if ($path === $x || strncmp($path, $x . '/', strlen($x) + 1) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Kernel libraries a release replaced (the releases themselves are permanent and cannot say so): a site
     * requirement matching one of these goes when the release does not list it. zetacomponents/* became
     * se7enxweb/expcomponents-* in 6.0.x; ezsystems/ezpublish-legacy-installer became
     * se7enxweb/exponential-legacy-installer (both declare eZ\Publish\Composer\LegacyInstaller, so both cannot run).
     */
    public const RETIRED_KERNEL_LIBRARIES = ['zetacomponents/*', 'ezsystems/ezpublish-legacy-installer'];

    /**
     * @param array<string,mixed> $install the install's composer.json
     * @param array<string,mixed> $target the release's composer.json
     * @param list<array<string,mixed>> $locked the packages of the install's composer.lock
     * @param list<string> $drop packages the person asked to drop (--drop=a/b,c/*)
     * @return array{json: array<string,mixed>, kept: array<string,string>, dropped: list<string>, added: list<string>, changed: list<string>, update: list<string>}
     */
    public static function merge(array $install, array $target, array $locked, array $drop = []): array
    {
        $byName = [];
        foreach ($locked as $p) {
            if (isset($p['name'])) {
                $byName[strtolower((string) $p['name'])] = $p;
            }
        }
        $json = $target;
        $req = (array) ($target['require'] ?? []);
        $old = (array) ($install['require'] ?? []);
        $removed = self::removedBy($target, $drop);
        $kept = [];
        $keptLibraries = [];
        $dropped = [];
        foreach ($old as $name => $c) {
            if (isset($req[$name]) || strpos((string) $name, '/') === false) {
                continue;
            }
            if (self::matches((string) $name, $removed)) {
                $dropped[] = (string) $name;
                continue;
            }
            $lockedPkg = $byName[strtolower((string) $name)] ?? [];
            if ($lockedPkg === []) {
                // required but never installed (not in composer.lock): nothing the site runs goes with it
                $dropped[] = (string) $name;
                continue;
            }
            $type = (string) ($lockedPkg['type'] ?? '');
            if (in_array($type, self::EXTENSION_TYPES, true)) {
                // an extension package: its locked version or newer (the release's own packages may need a newer one)
                $v = ltrim((string) ($lockedPkg['version'] ?? ''), 'vV');
                $req[$name] = preg_match('/^\d+(\.\d+)*$/', $v) ? '>=' . $v : '*';
            } else {
                // any other package of the site (a payment library ...): its own constraint, left at its locked version
                $req[$name] = $c;
                $keptLibraries[] = (string) $name;
            }
            $kept[$name] = (string) $req[$name];
        }
        $json['require'] = $req;
        $goingPlugins = [];
        foreach ($dropped as $name) {
            $t = (string) ($byName[strtolower($name)]['type'] ?? '');
            if ($t === 'composer-plugin' || $t === 'composer-installer' || isset($install['config']['allow-plugins'][$name])) {
                $goingPlugins[] = $name;
            }
        }
        // a plugin the release retired that came in only as a dependency (ezsystems/ezpublish-legacy-installer under
        // the -ls extension packages of 6.0.0) is not required by name, but in composer.lock, in vendor/ and allowed
        // by the install, so Composer still loaded it; this Composer 1 installer then broke the update's parallel
        // install ("Install of opis/string failed ... directory does not exist")
        foreach ($byName as $name => $p) {
            $t = (string) ($p['type'] ?? '');
            if (self::matches((string) $name, $removed) && ($t === 'composer-plugin' || $t === 'composer-installer' || isset($install['config']['allow-plugins'][(string) ($p['name'] ?? $name)]))) {
                $goingPlugins[] = (string) ($p['name'] ?? $name);
            }
        }
        $json = self::mergeAllowPlugins($json, $install, array_values(array_unique($goingPlugins)));
        $added = [];
        $changed = [];
        foreach ($req as $name => $c) {
            if (strpos((string) $name, '/') === false || isset($kept[$name])) {
                continue;
            }
            if (!isset($byName[strtolower((string) $name)])) {
                $added[] = (string) $name;
            } elseif (isset($old[$name]) && (string) $old[$name] !== (string) $c) {
                $changed[] = (string) $name;
            }
        }
        $all = [];
        foreach (array_merge(array_keys($req), array_keys((array) ($json['require-dev'] ?? []))) as $name) {
            if (strpos((string) $name, '/') !== false && !in_array((string) $name, $keptLibraries, true)) {
                $all[] = (string) $name;
            }
        }
        return ['json' => $json, 'kept' => $kept, 'dropped' => $dropped, 'added' => $added, 'changed' => $changed,
            'update' => array_values(array_unique($all))];
    }

    /**
     * config.allow-plugins: the release's decisions, plus the install's for every plugin the release does not name.
     * Composer refuses to start when a plugin installed in vendor/ is not allowed, even one the update is about to
     * remove: share.exponential.earth (2026-12-03) allowed ezsystems/ezpublish-legacy-installer, the merged file
     * carried only the release's list, and the libraries stage stopped with "contains a Composer plugin which is
     * blocked by your allow-plugins config". A boolean on the release's side stays as it is.
     * A plugin of a package that goes in this update ($going) is set to false: allowed, Composer loads it from
     * vendor/ at start, and a retired plugin that declares the same classes as the release's (the old
     * ezsystems/ezpublish-legacy-installer and se7enxweb/exponential-legacy-installer both declare
     * eZ\Publish\Composer\LegacyInstaller) keeps its old class in the process: the new installer then failed on
     * every exponential-extension package ("Installer only supports ezpublish-legacy and ezpublish-legacy-extension").
     * Disabled, it is never loaded, and Composer removes it.
     * @param array<string,mixed> $json the merged composer.json @param array<string,mixed> $install
     * @param list<string> $going packages that leave the install in this update
     * @return array<string,mixed>
     */
    public static function mergeAllowPlugins(array $json, array $install, array $going = []): array
    {
        $mine = $install['config']['allow-plugins'] ?? null;
        $theirs = $json['config']['allow-plugins'] ?? [];
        if (!is_array($theirs) || ((!is_array($mine) || $mine === []) && $going === [])) {
            return $json;
        }
        $release = $theirs;
        foreach (is_array($mine) ? $mine : [] as $name => $allowed) {
            if (!array_key_exists($name, $release)) {
                $theirs[$name] = $allowed;
            }
        }
        foreach ($going as $name) {
            if (!array_key_exists($name, $release) && strpos($name, '*') === false) {
                $theirs[$name] = false;
            }
        }
        $config = isset($json['config']) && is_array($json['config']) ? $json['config'] : [];
        $config['allow-plugins'] = $theirs;
        $json['config'] = $config;
        return $json;
    }

    /**
     * What may go: the packages the release marks as removed (its "replace", its extra.xne.removed[]), the kernel
     * libraries releases replaced (RETIRED_KERNEL_LIBRARIES) and the person's --drop list. Names, or "vendor/*".
     * @param array<string,mixed> $target @param list<string> $drop @return list<string>
     */
    public static function removedBy(array $target, array $drop = []): array
    {
        $r = array_keys((array) ($target['replace'] ?? []));
        foreach ((array) ($target['extra']['xne']['removed'] ?? []) as $x) {
            $r[] = (string) $x;
        }
        $r = array_merge($r, self::RETIRED_KERNEL_LIBRARIES, $drop);
        return array_values(array_unique(array_filter(array_map(static function ($x): string {
            return strtolower(trim((string) $x));
        }, $r), 'strlen')));
    }

    /** True when $name is one of $patterns ("a/b", or "a/*" for a whole vendor). @param list<string> $patterns */
    public static function matches(string $name, array $patterns): bool
    {
        $n = strtolower($name);
        foreach ($patterns as $p) {
            if ($p === $n || (substr($p, -2) === '/*' && strncmp($n, substr($p, 0, -1), strlen($p) - 1) === 0)) {
                return true;
            }
        }
        return false;
    }

    /** composer.json as Composer writes it (4 spaces, slashes and unicode as they are), with a final newline. */
    public static function encode(array $json): string
    {
        return json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /** @return list<array<string,mixed>> */
    public static function lockPackages(string $lock): array
    {
        if (!is_file($lock)) {
            return [];
        }
        $j = json_decode((string) file_get_contents($lock), true);
        return array_values(array_filter(array_merge((array) ($j['packages'] ?? []), (array) ($j['packages-dev'] ?? [])), 'is_array'));
    }

    /**
     * The extension folder the legacy installer gives a package (extra.exponential-extension-name, else
     * extra.ezpublish-legacy-extension-name, else extra.installer-name, else the package name after the vendor), or
     * null when it is no extension package.
     */
    public static function extensionFolder(array $p): ?string
    {
        if (!in_array((string) ($p['type'] ?? ''), self::EXTENSION_TYPES, true)) {
            return null;
        }
        $name = (string) ($p['name'] ?? '');
        $dir = '';
        foreach (self::EXTENSION_NAME_KEYS as $k) {
            if (isset($p['extra'][$k]) && is_string($p['extra'][$k]) && $p['extra'][$k] !== '') {
                $dir = $p['extra'][$k];
                break;
            }
        }
        if ($dir === '') {
            $dir = substr((string) strrchr('/' . $name, '/'), 1);
        }
        return $dir !== '' && Fs::safeRel($dir) && strpos($dir, '/') === false ? $dir : null;
    }

    /** "vendor/composer/../../extension/x" -> "extension/x"; null when it leaves the install. */
    private static function normalise(string $p): ?string
    {
        $out = [];
        foreach (explode('/', str_replace('\\', '/', $p)) as $s) {
            if ($s === '' || $s === '.') {
                continue;
            }
            if ($s === '..') {
                if (!$out) {
                    return null;
                }
                array_pop($out);
                continue;
            }
            $out[] = $s;
        }
        return implode('/', $out);
    }
}

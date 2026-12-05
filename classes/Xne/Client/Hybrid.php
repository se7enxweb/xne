<?php
declare(strict_types=1);

namespace Xne\Client;

use Xne\Ini;

/**
 * Hybrid: a 5.x Symfony project with ezpublish_legacy/ (doc/legacy-upgrades.md, section 5; kernel documentation 15.5,
 * 15.6). Reads its YAML configuration (a small subset reader: maps, scalars, lists, no anchors or tags; no Symfony
 * needed), finds what Symfony injected into the legacy kernel (database, secret, var_dir, siteaccesses) and lists the
 * Symfony side that is left behind. Read only: the project is never written.
 */
final class Hybrid
{
    /** The configuration folders of the 5.x project layouts (ezpublish/ in 5.x, app/ in later bridges). */
    public const CONFIG_DIRS = ['ezpublish/config', 'app/config'];

    /**
     * A YAML subset: nested maps by indentation, "- " lists of scalars or maps, quoted and plain scalars, # comments,
     * %parameter% references left as they are. @return array<string,mixed>
     */
    public static function yaml(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\r?\n/', $text) as $raw) {
            $l = rtrim(preg_replace('/(^|\s)#.*$/', '', $raw) ?? '');
            if (trim($l) === '' || trim($l) === '---') {
                continue;
            }
            $lines[] = [strlen($l) - strlen(ltrim($l)), ltrim($l)];
        }
        $i = 0;
        return (array) self::block($lines, $i, 0);
    }

    /** @param list<array{0: int, 1: string}> $lines @return mixed */
    private static function block(array $lines, int &$i, int $indent)
    {
        $map = [];
        $list = null;
        while ($i < count($lines)) {
            [$ind, $t] = $lines[$i];
            if ($ind < $indent) {
                break;
            }
            if (strncmp($t, '- ', 2) === 0 || $t === '-') {
                $list = $list ?? [];
                $item = trim(substr($t, 1));
                $i++;
                if ($item === '') {
                    $list[] = self::block($lines, $i, $ind + 1);
                } elseif (preg_match('/^([^:\'"]+):\s*(.*)$/', $item, $m)) {
                    // "- key: value" opens a map item
                    $sub = [trim($m[1]) => $m[2] === '' ? self::block($lines, $i, $ind + 3) : self::scalar($m[2])];
                    if ($i < count($lines) && $lines[$i][0] > $ind) {
                        $more = self::block($lines, $i, $lines[$i][0]);
                        $sub = array_merge($sub, is_array($more) ? $more : []);
                    }
                    $list[] = $sub;
                } else {
                    $list[] = self::scalar($item);
                }
                continue;
            }
            if (!preg_match('/^((?:"[^"]*"|\'[^\']*\'|[^:])+?):(?:\s+(.*)|)$/', $t, $m)) {
                $i++;
                continue;
            }
            $key = trim($m[1], " \"'");
            $val = $m[2] ?? '';
            $i++;
            if ($val === '' || $val === '|' || $val === '>') {
                $map[$key] = ($i < count($lines) && $lines[$i][0] > $ind) ? self::block($lines, $i, $lines[$i][0]) : null;
            } else {
                $map[$key] = self::scalar($val);
            }
        }
        return $list ?? $map;
    }

    /** @return mixed */
    private static function scalar(string $v)
    {
        $v = trim($v);
        if ($v === '~' || strtolower($v) === 'null') {
            return null;
        }
        if (strtolower($v) === 'true' || strtolower($v) === 'false') {
            return strtolower($v) === 'true';
        }
        if (preg_match('/^"(.*)"$/', $v, $m)) {
            return stripcslashes($m[1]);
        }
        if (preg_match("/^'(.*)'$/", $v, $m)) {
            return str_replace("''", "'", $m[1]);
        }
        if (preg_match('/^\[(.*)\]$/', $v, $m)) {
            return $m[1] === '' ? [] : array_map([self::class, 'scalar'], array_map('trim', explode(',', $m[1])));
        }
        if (preg_match('/^\{(.*)\}$/', $v, $m)) {
            $out = [];
            foreach ($m[1] === '' ? [] : explode(',', $m[1]) as $pair) {
                $kv = explode(':', $pair, 2);
                $out[trim($kv[0], " \"'")] = self::scalar($kv[1] ?? '');
            }
            return $out;
        }
        if (preg_match('/^-?\d+$/', $v)) {
            return (int) $v;
        }
        return $v;
    }

    /** The project's configuration: parameters.yml merged (parameters), ezpublish.yml (or its includes). @return array<string,mixed> */
    public static function config(string $project): array
    {
        $params = [];
        $ez = [];
        $doctrine = [];
        $files = [];
        foreach (self::CONFIG_DIRS as $dir) {
            foreach (['parameters.yml', 'ezpublish.yml', 'ezplatform.yml', 'config.yml', 'ezpublish_prod.yml'] as $f) {
                $p = $project . '/' . $dir . '/' . $f;
                if (!is_file($p)) {
                    continue;
                }
                $files[] = $dir . '/' . $f;
                $y = self::yaml((string) file_get_contents($p));
                $params = array_merge($params, (array) ($y['parameters'] ?? []));
                foreach (['ezpublish', 'ezplatform'] as $k) {
                    if (isset($y[$k]) && is_array($y[$k])) {
                        $ez = array_replace_recursive($ez, $y[$k]);
                    }
                }
                if (isset($y['doctrine']) && is_array($y['doctrine'])) {
                    $doctrine = array_replace_recursive($doctrine, $y['doctrine']);
                }
            }
        }
        $resolve = static function ($v) use ($params) {
            if (is_string($v) && preg_match('/^%([^%]+)%$/', $v, $m) && array_key_exists($m[1], $params)) {
                return $params[$m[1]];
            }
            return $v;
        };
        return ['files' => $files, 'parameters' => $params, 'ezpublish' => $ez, 'doctrine' => $doctrine, 'resolve' => $resolve];
    }

    /**
     * The database the hybrid really used (Symfony's Doctrine connection: parameters.yml / ezpublish.yml), as a
     * Factory settings map, or null when the YAML does not say. @return array<string,string>|null
     */
    public static function dbSettings(string $project): ?array
    {
        $c = self::config($project);
        $r = $c['resolve'];
        $p = $c['parameters'];
        $conn = [];
        foreach ((array) ($c['ezpublish']['repositories'] ?? []) as $repo) {
            if (is_array($repo) && isset($repo['engine'])) {
                break;
            }
        }
        $dbal = (array) ($c['doctrine']['dbal'] ?? []);
        if (isset($dbal['connections']) && is_array($dbal['connections'])) {
            $conn = (array) (reset($dbal['connections']) ?: []);
        } elseif ($dbal !== []) {
            $conn = $dbal;
        }
        $get = static function (string $k, string $param) use ($conn, $p, $r) {
            $v = $conn[$k] ?? ($p[$param] ?? null);
            return $r($v);
        };
        $driver = (string) $get('driver', 'database_driver');
        $name = (string) $get('dbname', 'database_name');
        if ($name === '' || $driver === '') {
            return null;
        }
        $impl = ['pdo_mysql' => 'ezmysqli', 'mysqli' => 'ezmysqli', 'pdo_pgsql' => 'ezpostgresql', 'oci8' => 'ezoracle'][$driver] ?? $driver;
        return [
            'implementation' => $impl,
            'engine' => \Xne\Db\Factory::engineOf($impl),
            'server' => (string) $get('host', 'database_host'),
            'port' => (string) ($get('port', 'database_port') ?? ''),
            'user' => (string) $get('user', 'database_user'),
            'password' => (string) $get('password', 'database_password'),
            'database' => $name,
            'socket' => (string) ($get('unix_socket', 'database_socket') ?? ''),
            'siteaccesses' => '',
        ];
    }

    /**
     * The settings Symfony injected into the legacy kernel, as LegacySettings operations on the carried copies
     * (table 15.6): the database, the form token secret, VarDir, the siteaccess list, the default siteaccess, the
     * matching, the languages per siteaccess. Only values the YAML names. @return list<array<string,mixed>>
     */
    public static function settingsOps(string $project): array
    {
        $c = self::config($project);
        $ops = [];
        $g = 'settings/override/site.ini.append.php';
        $db = self::dbSettings($project);
        if ($db !== null) {
            foreach (['implementation' => 'DatabaseImplementation', 'server' => 'Server', 'port' => 'Port', 'user' => 'User', 'database' => 'Database', 'socket' => 'Socket'] as $k => $ini) {
                $v = (string) $db[$k];
                if ($k === 'socket' && $v === '') {
                    $v = 'disabled';
                }
                if ($v !== '' || $k === 'port') {
                    if ($k === 'port' && $v === '') {
                        continue;
                    }
                    $ops[] = ['op' => 'set', 'file' => $g, 'section' => 'DatabaseSettings', 'key' => $ini, 'value' => $v, 'from' => 'Doctrine connection'];
                }
            }
            if ($db['password'] !== '') {
                $ops[] = ['op' => 'set', 'file' => $g, 'section' => 'DatabaseSettings', 'key' => 'Password', 'value' => '', 'hidden' => 'password', 'from' => 'Doctrine connection'];
            }
        }
        $sa = (array) ($c['ezpublish']['siteaccess'] ?? []);
        $list = array_values(array_filter(array_map('strval', (array) ($sa['list'] ?? [])), 'strlen'));
        if ($list) {
            $ops[] = ['op' => 'array', 'file' => $g, 'section' => 'SiteAccessSettings', 'key' => 'AvailableSiteAccessList', 'values' => $list, 'from' => 'ezpublish.siteaccess.list'];
            $ops[] = ['op' => 'array', 'file' => $g, 'section' => 'SiteSettings', 'key' => 'SiteList', 'values' => $list, 'from' => 'ezpublish.siteaccess.list'];
        }
        if (!empty($sa['default_siteaccess'])) {
            $ops[] = ['op' => 'set', 'file' => $g, 'section' => 'SiteSettings', 'key' => 'DefaultAccess', 'value' => (string) $sa['default_siteaccess'], 'from' => 'ezpublish.siteaccess.default_siteaccess'];
        }
        $match = (array) ($sa['match'] ?? []);
        $order = [];
        foreach ($match as $type => $conf) {
            $type = ltrim((string) $type, '\\');
            if ($type === 'URIElement') {
                $order[] = 'uri';
                $ops[] = ['op' => 'set', 'file' => $g, 'section' => 'SiteAccessSettings', 'key' => 'URIMatchType', 'value' => 'element', 'from' => 'match URIElement'];
                $ops[] = ['op' => 'set', 'file' => $g, 'section' => 'SiteAccessSettings', 'key' => 'URIMatchElement', 'value' => (string) $conf, 'from' => 'match URIElement'];
            } elseif ($type === 'Map\\URI') {
                $order[] = 'uri';
                $ops[] = ['op' => 'set', 'file' => $g, 'section' => 'SiteAccessSettings', 'key' => 'URIMatchType', 'value' => 'map', 'from' => 'match Map\\URI'];
                $ops[] = ['op' => 'array', 'file' => $g, 'section' => 'SiteAccessSettings', 'key' => 'URIMatchMapItems', 'values' => self::pairs((array) $conf), 'from' => 'match Map\\URI'];
            } elseif ($type === 'Map\\Host') {
                $order[] = 'host';
                $ops[] = ['op' => 'set', 'file' => $g, 'section' => 'SiteAccessSettings', 'key' => 'HostMatchType', 'value' => 'map', 'from' => 'match Map\\Host'];
                $ops[] = ['op' => 'array', 'file' => $g, 'section' => 'SiteAccessSettings', 'key' => 'HostMatchMapItems', 'values' => self::pairs((array) $conf), 'from' => 'match Map\\Host'];
            } elseif ($type === 'HostElement') {
                $order[] = 'host';
                $ops[] = ['op' => 'set', 'file' => $g, 'section' => 'SiteAccessSettings', 'key' => 'HostMatchType', 'value' => 'element', 'from' => 'match HostElement'];
                $ops[] = ['op' => 'set', 'file' => $g, 'section' => 'SiteAccessSettings', 'key' => 'HostMatchElement', 'value' => (string) $conf, 'from' => 'match HostElement'];
            } else {
                $ops[] = ['op' => 'warn', 'file' => $g, 'message' => "siteaccess matcher $type: write its [SiteAccessSettings] by hand (chapter 15.6, table Siteaccesses)"];
            }
        }
        if ($order) {
            $ops[] = ['op' => 'set', 'file' => $g, 'section' => 'SiteAccessSettings', 'key' => 'MatchOrder', 'value' => implode(';', array_values(array_unique($order))), 'from' => 'ezpublish.siteaccess.match'];
        }
        $secret = $c['parameters']['secret'] ?? null;
        if (is_string($secret) && strlen($secret) >= 16 && $secret !== 'ThisTokenIsNotSoSecretChangeIt') {
            $ops[] = ['op' => 'set', 'file' => $g, 'section' => 'HTMLForms', 'key' => 'Secret', 'value' => '', 'hidden' => 'secret', 'from' => 'kernel.secret'];
        }
        foreach ((array) ($c['ezpublish']['system'] ?? []) as $scope => $conf) {
            if (!is_array($conf)) {
                continue;
            }
            $file = in_array((string) $scope, $list, true) ? 'settings/siteaccess/' . $scope . '/site.ini.append.php' : ($scope === 'default' || $scope === 'global' ? $g : null);
            if ($file === null) {
                continue;
            }
            if (!empty($conf['languages']) && is_array($conf['languages'])) {
                $langs = array_values(array_map('strval', $conf['languages']));
                $ops[] = ['op' => 'array', 'file' => $file, 'section' => 'RegionalSettings', 'key' => 'SiteLanguageList', 'values' => $langs, 'from' => "system.$scope.languages"];
                $ops[] = ['op' => 'set', 'file' => $file, 'section' => 'RegionalSettings', 'key' => 'ContentObjectLocale', 'value' => $langs[0], 'from' => "system.$scope.languages"];
            }
            if (!empty($conf['var_dir'])) {
                $ops[] = ['op' => 'set', 'file' => $file, 'section' => 'FileSettings', 'key' => 'VarDir', 'value' => (string) $c['resolve']($conf['var_dir']), 'from' => "system.$scope.var_dir"];
            }
        }
        return $ops;
    }

    /** @param array<string,mixed> $map @return list<string> "key;value" items */
    private static function pairs(array $map): array
    {
        $out = [];
        foreach ($map as $k => $v) {
            $out[] = $k . ';' . (string) $v;
        }
        return $out;
    }

    /** A value the plan never carries (it is read again when it is written): the database password, the secret. */
    public static function hiddenValue(string $project, string $what): string
    {
        if ($what === 'password') {
            return (string) (self::dbSettings($project)['password'] ?? '');
        }
        if ($what === 'secret') {
            return (string) (self::config($project)['parameters']['secret'] ?? '');
        }
        return '';
    }

    /** The Symfony side that stays behind (bundles, own code, routes, templates), listed for the plan. @return array<string,mixed> */
    public static function inventory(string $project): array
    {
        $src = [];
        foreach ((array) @scandir($project . '/src') as $v) {
            $v = (string) $v;
            if ($v !== '' && $v[0] !== '.' && is_dir($project . '/src/' . $v)) {
                foreach ((array) @scandir($project . '/src/' . $v) as $b) {
                    $b = (string) $b;
                    if ($b !== '' && $b[0] !== '.') {
                        $src[] = "src/$v/$b";
                    }
                }
            }
        }
        $req = [];
        $j = is_file($project . '/composer.json') ? json_decode((string) file_get_contents($project . '/composer.json'), true) : null;
        foreach ((array) ($j['require'] ?? []) as $pkg => $c) {
            if (!preg_match('#^(php|ext-|ezsystems/ezpublish-(kernel|legacy|legacy-installer)$|symfony/|doctrine/|twig/|sensio/|incenteev/|ezsystems/(ezpublish-legacy-installer|platform-ui|repository-forms)$)#', (string) $pkg)) {
                $req[(string) $pkg] = (string) $c;
            }
        }
        $c = self::config($project);
        $notice = [];
        if ($src) {
            $notice[] = count($src) . ' bundle(s) of your own in src/: each is rewritten as an extension or dropped (chapter 15.4); xne does not carry Symfony code';
        }
        return ['config_files' => $c['files'], 'bundles' => $src, 'packages' => $req, 'notes' => $notice,
            'legacy_settings_injected' => count(self::settingsOps($project))];
    }

    /** True when the legacy INI of a hybrid has database settings of its own (rare; Symfony's win either way). */
    public static function legacyHasDb(string $legacyRoot): bool
    {
        $ini = Ini::load(Ini::candidates($legacyRoot . '/settings/override', 'site.ini'));
        return (string) $ini->get('DatabaseSettings', 'Database', '') !== '';
    }
}

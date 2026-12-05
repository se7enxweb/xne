<?php
declare(strict_types=1);

namespace Xne\Client;

use Xne\Fs;
use Xne\Ini;
use Xne\IniEdit;

/**
 * LegacySettings: the settings of an old install brought to Exponential 6 (kernel documentation 14.7, 15.6), on the
 * copies carried into the new tree, one setting at a time with IniEdit (every other line kept). The plan lists every
 * change; values that are secrets (the form token secret) are never printed.
 */
final class LegacySettings
{
    /** Form token secrets the releases shipped in their own settings: public, so never a site's secret. */
    public const PUBLIC_SECRETS = ['ez', 'ThisTokenIsNotSoSecretChangeIt'];

    /** Where settings live in a legacy tree: carried as they are, then edited. */
    public const DIRS = ['settings/override', 'settings/siteaccess'];

    /**
     * The changes, as operations on paths relative to the install:
     *  rename  {from, to, wrap}: *.ini.append and *.ini.php become *.ini.append.php (wrapped in the INI header)
     *  set     {file, section, key, value, secret?}
     *  array   {file, section, key, values}
     *  warn    {file, message}
     * @param list<array<string,mixed>> $extensions LegacyExtensions::classify()
     * @param array<string,mixed> $opt charset_converted (bool)
     * @return list<array<string,mixed>>
     */
    public static function plan(string $legacyRoot, array $extensions, array $opt = []): array
    {
        $ops = [];
        $files = [];
        foreach (self::DIRS as $d) {
            if (!is_dir($legacyRoot . '/' . $d)) {
                continue;
            }
            foreach (Fs::walk($legacyRoot . '/' . $d) as $r) {
                $files[] = $d . '/' . $r;
            }
        }
        sort($files);
        $names = array_flip($files);
        // 1. file names: *.ini.append and *.ini.php are deprecated since 4.4; a web server that is misconfigured would
        // hand them out as text
        $final = [];
        foreach ($files as $f) {
            $to = $f;
            if (preg_match('/\.ini\.append$/', $f)) {
                $to = $f . '.php';
            } elseif (preg_match('/\.ini\.php$/', $f)) {
                $to = substr($f, 0, -4) . '.append.php';
            }
            if ($to !== $f) {
                if (isset($names[$to])) {
                    $ops[] = ['op' => 'warn', 'file' => $f, 'message' => "both $f and $to exist: the kernel reads both; merge $f into $to by hand"];
                    $final[] = $f;
                    continue;
                }
                $head = (string) @file_get_contents($legacyRoot . '/' . $f, false, null, 0, 64);
                $ops[] = ['op' => 'rename', 'from' => $f, 'to' => $to, 'wrap' => strncmp(ltrim($head), '<?php', 5) !== 0];
            }
            $final[] = $to;
        }
        $siteFiles = array_values(array_filter($final, static function ($f) {
            return (bool) preg_match('#/site\.ini\.append\.php$#', $f);
        }));
        $read = static function (string $f) use ($legacyRoot, $ops): Ini {
            foreach ($ops as $o) {
                if ($o['op'] === 'rename' && $o['to'] === $f) {
                    $f = $o['from'];
                }
            }
            return Ini::load([$legacyRoot . '/' . $f]);
        };
        $global = 'settings/override/site.ini.append.php';

        // 2. the database implementation: ezmysql was removed (an alias keeps it working; written out for clarity)
        foreach ($siteFiles as $f) {
            if (strtolower((string) $read($f)->get('DatabaseSettings', 'DatabaseImplementation', '')) === 'ezmysql') {
                $ops[] = ['op' => 'set', 'file' => $f, 'section' => 'DatabaseSettings', 'key' => 'DatabaseImplementation', 'value' => 'ezmysqli'];
            }
        }

        // 3. ActiveExtensions: removed and replaced names out, successors in (LegacyExtensions)
        foreach ($siteFiles as $f) {
            $ini = $read($f);
            foreach (['ActiveExtensions', 'ActiveAccessExtensions'] as $key) {
                $list = $ini->get('ExtensionSettings', $key, null);
                if (!is_array($list)) {
                    continue;
                }
                $list = array_values(array_map('strval', $list));
                $new = LegacyExtensions::activeList($list, $extensions);
                if ($new !== $list) {
                    $ops[] = ['op' => 'array', 'file' => $f, 'section' => 'ExtensionSettings', 'key' => $key, 'values' => $new,
                        'was' => $list];
                }
            }
        }

        // 4. the form token secret: under Symfony it came from kernel.secret; since 6.0.15 a POST without a valid
        // token is refused, so a site must have its own. Only the site's own setting counts: settings/site.ini is
        // the release's and is replaced (5.x shipped Secret=ThisTokenIsNotSoSecretChangeIt there, a public value)
        $g = Ini::load([$legacyRoot . '/' . $global]);
        $secret = (string) $g->get('HTMLForms', 'Secret', '');
        if ($secret === '' || in_array($secret, self::PUBLIC_SECRETS, true) || strlen($secret) < 16) {
            $ops[] = ['op' => 'set', 'file' => $global, 'section' => 'HTMLForms', 'key' => 'Secret', 'value' => '', 'secret' => true];
        }

        // 5. charset: utf-8 once the database is UTF-8
        if (!empty($opt['charset_converted'])) {
            foreach ($final as $f) {
                if (preg_match('#/i18n\.ini\.append\.php$#', $f) && strtolower((string) $read($f)->get('CharacterSettings', 'Charset', 'utf-8')) !== 'utf-8') {
                    $ops[] = ['op' => 'set', 'file' => $f, 'section' => 'CharacterSettings', 'key' => 'Charset', 'value' => 'utf-8'];
                }
            }
            foreach ($siteFiles as $f) {
                $c = (string) $read($f)->get('DatabaseSettings', 'Charset', '');
                if ($c !== '' && strtolower($c) !== 'utf-8') {
                    $ops[] = ['op' => 'set', 'file' => $f, 'section' => 'DatabaseSettings', 'key' => 'Charset', 'value' => 'utf-8'];
                }
            }
        }

        // 6. left to a person, listed: YUI keys (they mean nothing now), the 4.6 user-tab override rules
        foreach ($final as $f) {
            if (preg_match('#/ezjscore\.ini\.append\.php$#', $f)) {
                $txt = (string) @file_get_contents($legacyRoot . '/' . self::source($ops, $f));
                if (preg_match('/^\s*(ExternalScripts\[yui|LocalScripts\[yui|\[YUI3\]|PreferredLibrary\s*=\s*yui)/mi', $txt)) {
                    $ops[] = ['op' => 'warn', 'file' => $f, 'message' => 'YUI keys (ExternalScripts[yui*], LocalScripts[yui*], [YUI3], PreferredLibrary=yui3) mean nothing in Exponential 6; delete them'];
                }
            }
            if (preg_match('#/override\.ini\.append\.php$#', $f)) {
                $txt = (string) @file_get_contents($legacyRoot . '/' . self::source($ops, $f));
                if (preg_match('/^\s*\[(window_controls|windows)\]/mi', $txt)) {
                    $ops[] = ['op' => 'warn', 'file' => $f, 'message' => 'the [window_controls] / [windows] override blocks of the old admin user tab point at templates that are gone; remove them'];
                }
            }
        }
        return $ops;
    }

    /** @param list<array<string,mixed>> $ops */
    private static function source(array $ops, string $f): string
    {
        foreach ($ops as $o) {
            if ($o['op'] === 'rename' && $o['to'] === $f) {
                return (string) $o['from'];
            }
        }
        return $f;
    }

    /**
     * The paths the carry-over leaves out because they are written under a new name. @param list<array<string,mixed>> $ops
     * @return list<string>
     */
    public static function renamedFrom(array $ops): array
    {
        $out = [];
        foreach ($ops as $o) {
            if ($o['op'] === 'rename') {
                $out[] = (string) $o['from'];
            }
        }
        return $out;
    }

    /**
     * Applies the operations to the carried copies under $root. A secret value is made here (random) and never
     * returned. @param list<array<string,mixed>> $ops @return list<string> what was done, one line each
     */
    public static function apply(string $root, array $ops, string $legacyRoot, ?string $project = null): array
    {
        $done = [];
        foreach ($ops as $o) {
            if ($o['op'] === 'rename') {
                // the carry-over leaves the old name out (renamedFrom()); the file is written under its new name
                $src = $legacyRoot . '/' . $o['from'];
                if (!is_file($src)) {
                    continue;
                }
                $txt = (string) file_get_contents($src);
                if (!empty($o['wrap'])) {
                    $txt = "<?php /* #?ini charset=\"utf-8\"?\n\n" . rtrim($txt) . "\n*/ ?>\n";
                }
                Fs::mkdir(dirname($root . '/' . $o['to']));
                Fs::atomicWrite($root . '/' . $o['to'], $txt, 0644);
                $done[] = 'renamed ' . $o['from'] . ' -> ' . $o['to'];
            } elseif ($o['op'] === 'set' || $o['op'] === 'array') {
                $path = $root . '/' . $o['file'];
                $txt = is_file($path) ? (string) file_get_contents($path) : "<?php /* #?ini charset=\"utf-8\"?\n\n*/ ?>\n";
                if ($o['op'] === 'array') {
                    $txt = IniEdit::setArray($txt, (string) $o['section'], (string) $o['key'], array_map('strval', (array) $o['values']));
                    $done[] = $o['file'] . ': [' . $o['section'] . '] ' . $o['key'] . '[] = ' . implode(', ', (array) $o['values']);
                } else {
                    if (!empty($o['hidden'])) {
                        // read from the project now: the plan never holds a password or a secret
                        $value = $project !== null ? Hybrid::hiddenValue($project, (string) $o['hidden']) : '';
                        if ($value === '') {
                            continue;
                        }
                    } else {
                        $value = !empty($o['secret']) ? bin2hex(random_bytes(32)) : (string) $o['value'];
                    }
                    $txt = IniEdit::setValue($txt, (string) $o['section'], (string) $o['key'], $value);
                    $done[] = $o['file'] . ': [' . $o['section'] . '] ' . $o['key'] . '=' . (!empty($o['secret']) ? '(a new random value)' : (!empty($o['hidden']) ? '(from ' . ($o['from'] ?? 'the project') . ', not shown)' : $value));
                }
                Fs::atomicWrite($path, $txt, 0644);
            }
        }
        return $done;
    }
}

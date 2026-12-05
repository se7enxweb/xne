<?php
declare(strict_types=1);

use Xne\Client\Detect;
use Xne\Client\Product;
use Xne\XneException;

/**
 * A legacy tree whose lib/version.php is written the way the real release wrote it (checked against the tags of
 * ezsystems/ezpublish-legacy and se7enxweb/exponential, 2026-12-04).
 * @param array<string,string> $files
 */
function t_legacy_tree(string $dir, string $versionPhp, array $files = []): string
{
    \Xne\Fs::atomicWrite($dir . '/lib/version.php', $versionPhp);
    \Xne\Fs::mkdir($dir . '/kernel');
    \Xne\Fs::mkdir($dir . '/settings');
    \Xne\Fs::atomicWrite($dir . '/index.php', "<?php\n");
    foreach ($files as $p => $c) {
        \Xne\Fs::atomicWrite($dir . '/' . $p, $c);
    }
    return $dir;
}

function t_version_php(string $maj, string $min, string $rel, string $state, string $alias, string $edition = ''): string
{
    return "<?php\nclass eZPublishSDK\n{\n    const VERSION_MAJOR = $maj;\n    const VERSION_MINOR = $min;\n    const VERSION_RELEASE = $rel;\n"
        . "    const VERSION_STATE = '$state';\n    const VERSION_DEVELOPMENT = false;\n    const VERSION_ALIAS = '$alias';\n"
        . ($edition !== '' ? "    const EDITION = '$edition';\n" : '') . "}\n";
}

return [
    'Exponential 6.0.0 (edition still says eZ Publish) and 6.0.15 are the product exponential' => static function (): void {
        $a = Product::detect(t_legacy_tree(t_scratch('prod-600'), t_version_php('6', '0', '0', 'stable', '6.0', 'eZ Publish')));
        t_same('exponential', $a['id']);
        t_same(null, $a['method'], 'no migration: file patch / git as before');
        t_same('6.0', $a['line']);
        $b = Product::detect(t_legacy_tree(t_scratch('prod-6015'), t_version_php('6', '0', '15', 'stable', '6.0', 'Exponential')));
        t_same('exponential', $b['id']);
        t_same('6.0.15', $b['declared']);
    },
    '4.0 to 4.7 are ezpublish4, migrated' => static function (): void {
        foreach (['4.0.0' => '4.0', '4.4.0' => '4.4', '4.7.0' => '4.7'] as $v => $alias) {
            [$ma, $mi, $re] = explode('.', $v);
            $p = Product::detect(t_legacy_tree(t_scratch('prod-4'), t_version_php($ma, $mi, $re, '', $alias)));
            t_same('ezpublish4', $p['id'], $v);
            t_same('migrate', $p['method'], $v);
            t_same($alias, $p['line'], $v);
            t_same($v, $p['declared'], $v);
        }
    },
    '3.10 (EZ_SDK_ defines) is accepted as the start of the chain, 3.9 is refused with the documented path' => static function (): void {
        $def = static function (string $min, string $rel): string {
            return "<?php\ndefine( \"EZ_SDK_VERSION_MAJOR\", 3 );\ndefine( \"EZ_SDK_VERSION_MINOR\", $min );\ndefine( \"EZ_SDK_VERSION_RELEASE\", $rel );\n"
                . "define( \"EZ_SDK_VERSION_STATE\", '' );\ndefine( \"EZ_SDK_VERSION_ALIAS\", '3.$min' );\n";
        };
        $p = Product::detect(t_legacy_tree(t_scratch('prod-310'), $def('10', '1')));
        t_same('ezpublish4', $p['id']);
        t_same('3.10.1', $p['declared']);
        t_same('3.10.1', \Xne\Version::fromTree($p['legacy_root']), 'Version::fromTree reads the 3.x defines too');
        t_throws(XneException::class, static function () use ($def): void {
            Product::detect(t_legacy_tree(t_scratch('prod-39'), $def('9', '5')));
        }, '3.9');
    },
    'Community Project builds: 5.0.0alpha1 (2011.9 - 2013.01) and the year builds (2014.11) are ezpublish-cp; the database names the line' => static function (): void {
        $old = Product::detect(t_legacy_tree(t_scratch('prod-cp2012'), t_version_php('5', '0', '0', 'alpha1', '5.0')), '4.7.0');
        t_same('ezpublish-cp', $old['id']);
        t_same('4.7', $old['schema_line'], 'a 2012 build ran the 4.7 schema');
        $y = Product::detect(t_legacy_tree(t_scratch('prod-cp2014'), t_version_php('2014', '11', '0', 'alpha1', '5.4', 'eZ Publish Community Project')), '5.4.0alpha1');
        t_same('ezpublish-cp', $y['id']);
        t_same('5.4', $y['line'], 'the alias names the line, not the year');
        t_same('5.4', $y['schema_line']);
        t_same(true, $y['community']);
    },
    '5.x enterprise legacy-only and the 5.90 line are ezpublish5-legacy' => static function (): void {
        $e = Product::detect(t_legacy_tree(t_scratch('prod-54'), t_version_php('5', '4', '0', '', '5.4', 'eZ Publish')));
        t_same('ezpublish5-legacy', $e['id']);
        t_same('5.4', $e['line']);
        $n = Product::detect(t_legacy_tree(t_scratch('prod-590'), t_version_php('5', '90', '0', '', '5.90')));
        t_same('ezpublish5-legacy', $n['id']);
        t_same('5.90', $n['line']);
        $b = Product::detect(t_legacy_tree(t_scratch('prod-2017'), t_version_php('5', '97', '12', '', '2017.12')));
        t_same('ezpublish5-legacy', $b['id'], 'the 2017.12 legacy bridge build');
    },
    'a hybrid project is found from its root and from its ezpublish_legacy/; Detect reads the legacy tree' => static function (): void {
        $proj = t_scratch('prod-hybrid');
        t_legacy_tree($proj . '/ezpublish_legacy', t_version_php('2014', '11', '0', 'alpha1', '5.4', 'eZ Publish Community Project'));
        \Xne\Fs::atomicWrite($proj . '/ezpublish/EzPublishKernel.php', "<?php\n");
        \Xne\Fs::atomicWrite($proj . '/ezpublish/config/ezpublish.yml', "ezpublish:\n");
        \Xne\Fs::atomicWrite($proj . '/composer.json', json_encode(['require' => ['ezsystems/ezpublish-kernel' => '~5.4', 'ezsystems/ezpublish-legacy' => '~5.4'], 'extra' => ['symfony-app-dir' => 'ezpublish']]));
        foreach ([$proj, $proj . '/ezpublish_legacy', $proj . '/ezpublish_legacy/kernel', $proj . '/ezpublish/config'] as $start) {
            $p = Product::detect($start);
            t_same('ezpublish5-hybrid', $p['id'], $start);
            t_same(realpath($proj), $p['root'], $start);
            t_same(realpath($proj) . '/ezpublish_legacy', $p['legacy_root']);
        }
        t_same(realpath($proj), Detect::findRoot($proj . '/ezpublish_legacy'));
        $d = Detect::run(realpath($proj), false);
        t_same('ezpublish5-hybrid', $d['product']['id']);
        t_same('2014.11.0alpha1', $d['version'], 'the version comes from the legacy tree');
    },
    'a legacy tree named ezpublish_legacy without a Symfony project around it is legacy-only' => static function (): void {
        $proj = t_scratch('prod-nohybrid');
        t_legacy_tree($proj . '/ezpublish_legacy', t_version_php('5', '3', '0', '', '5.3', 'eZ Publish'));
        $p = Product::detect($proj . '/ezpublish_legacy');
        t_same('ezpublish5-legacy', $p['id']);
        t_same(null, $p['project_root']);
    },
    'a newer line than xne knows is refused' => static function (): void {
        t_throws(XneException::class, static function (): void {
            Product::detect(t_legacy_tree(t_scratch('prod-7'), t_version_php('7', '0', '0', '', '7.0')));
        });
    },
];

<?php
declare(strict_types=1);

use Xne\Client\LegacyExtensions;

return [
    'the status list ships with xne and names the old built-in extensions' => static function (): void {
        $m = LegacyExtensions::map();
        t_true(count($m) > 300, 'about 450 folders');
        t_same('kernel', $m['ezjscore']['action']);
        t_same('se7enxweb/ezfind', $m['ezfind']['package']);
        t_same('se7enxweb/expqueue', $m['ezscriptmonitor']['replaced_by']);
    },
    'a 4.x site: kernel, default, replaced, package, removed and its own extension, each handled; the order kept' => static function (): void {
        $old = t_scratch('ext-old');
        $tree = t_scratch('ext-tree');
        \Xne\Fs::atomicWrite($old . '/settings/override/site.ini.append.php', "<?php /*\n[ExtensionSettings]\nActiveExtensions[]\n"
            . "ActiveExtensions[]=mysite\nActiveExtensions[]=ezjscore\nActiveExtensions[]=ezdhtml\nActiveExtensions[]=ezwebin\nActiveExtensions[]=ezfind\n"
            . "ActiveExtensions[]=ezscriptmonitor\nActiveExtensions[]=ez_network\nActiveExtensions[]=ezodf\n*/ ?>\n");
        foreach (['mysite', 'ezjscore', 'ezdhtml', 'ezwebin', 'ezfind', 'ezscriptmonitor', 'ez_network', 'ezodf', 'oldunused'] as $e) {
            \Xne\Fs::atomicWrite("$old/extension/$e/ezinfo.php", "<?php\n");
        }
        \Xne\Fs::atomicWrite("$tree/extension/ezjscore/ezinfo.php", "<?php\n");
        \Xne\Fs::atomicWrite("$tree/composer.json", json_encode(['require' => ['se7enxweb/ezwebin' => '~6.0', 'se7enxweb/ezodf' => '*', 'se7enxweb/expqueue' => '*']]));
        $c = LegacyExtensions::classify($old, $tree);
        $by = [];
        foreach ($c as $x) {
            $by[$x['name']] = $x;
        }
        t_same('carry', $by['mysite']['action']);
        t_same('kernel', $by['ezjscore']['action']);
        t_same('replace', $by['ezdhtml']['action']);
        t_same('ezoe', $by['ezdhtml']['successor_extension']);
        t_same('default', $by['ezwebin']['action']);
        t_same('package', $by['ezfind']['action']);
        t_same('replace', $by['ezscriptmonitor']['action']);
        t_same('expqueue', $by['ezscriptmonitor']['successor_extension']);
        t_same('remove', $by['ez_network']['action']);
        t_same('carry', $by['oldunused']['action'], 'an unknown inactive folder is carried (it costs nothing and may be needed)');
        t_same(['mysite', 'ezjscore', 'ezoe', 'ezwebin', 'ezfind', 'expqueue', 'ezodf'],
            LegacyExtensions::activeList(['mysite', 'ezjscore', 'ezdhtml', 'ezwebin', 'ezfind', 'ezscriptmonitor', 'ez_network', 'ezodf'], $c));
        t_same(['se7enxweb/expqueue' => '*', 'se7enxweb/ezfind' => '*'], LegacyExtensions::requires($c));
        t_same(['extension/mysite', 'extension/oldunused'], LegacyExtensions::carried($c));
    },
    'successor names: a package, a kernel feature, none' => static function (): void {
        t_same(['extension' => 'expqueue', 'package' => 'se7enxweb/expqueue'], LegacyExtensions::successor('se7enxweb/expqueue', LegacyExtensions::map()));
        t_same(['extension' => 'expimageeditor', 'package' => null], LegacyExtensions::successor('expimageeditor (kernel)', []));
        t_same(['extension' => null, 'package' => null], LegacyExtensions::successor('kernel', []));
        t_same(['extension' => null, 'package' => null], LegacyExtensions::successor('kernel admin4', []));
    },
];

<?php
declare(strict_types=1);

// The libraries stage skipped on purpose. An install whose extensions are live git checkouts must never have Composer
// run over them, so its operator skips the libraries stage (--skip-stage=libraries, the setting libraries=skip). The
// kernel then still reported the libraries stage as pending and refused the later stages: "the stage libraries has 1
// pending step(s): run it first (or --force-order)" (a hosted install, 2026-11-28, rolled back). A kernel that knows
// --skip-stage with --reason records the skip; xne passes both, always with the operator's reason, and only to such a
// kernel. A fake kernel (upgrade.php that keeps the order rule and knows --skip-stage when its contract names it)
// checks it.

/** Releases v6.0.14 and v6.0.15 whose kernel knows --skip-stage or not; an install whose libraries stage is pending. */
function t_skip_world(string $name, bool $knowsSkip): array
{
    $s = t_scratch($name);
    $rel = $s . '/releases';
    $status = "<?php\necho json_encode(['format' => 'exp-upgrade/1', 'stages' => [['stage' => 'libraries', 'pending' => 1, 'steps' => [['id' => '6.0.15-libraries-install', 'state' => 'pending']]]], 'errors' => [], 'exit' => 0]), \"\\n\";\nexit(0);\n";
    $upgrade = <<<'PHP'
<?php
// test stand-in for exp:upgrade: the libraries stage is pending; a run without it refuses, unless the contract knows
// --skip-stage and the run passes --skip-stage=libraries with a --reason (an older kernel stops on an unknown option)
$contract = (string) @file_get_contents('kernel/private/classes/commands/upgradebase.php');
file_put_contents('var/upgrade-argv.json', json_encode(array_slice($argv, 1)));
$stages = [];
$skip = '';
$reason = '';
foreach ($argv as $a) {
    if (strpos($a, '--stages=') === 0) {
        $stages = explode(',', substr($a, 9));
    } elseif (strpos($a, '--skip-stage=') === 0) {
        $skip = substr($a, 13);
    } elseif (strpos($a, '--reason=') === 0) {
        $reason = substr($a, 9);
    }
}
if ($skip !== '' && strpos($contract, '[skip-stage:*]') === false) {
    fwrite(STDERR, "unknown option --skip-stage\n");
    exit(2);
}
if ($skip !== '' && $reason === '') {
    echo json_encode(['errors' => ['--skip-stage needs --reason'], 'stages' => []]), "\n";
    exit(2);
}
if (!in_array('libraries', $stages, true) && $skip !== 'libraries') {
    echo json_encode(['errors' => ['the stage libraries has 1 pending step(s): run it first (or --force-order)'], 'stages' => []]), "\n";
    exit(1);
}
if (in_array('database', $stages, true)) {
    $pdo = new PDO('sqlite:var/storage/sqlite3/test.db');
    $pdo->exec("UPDATE ezsite_data SET value='6.0.15stable' WHERE name='ezpublish-version'");
}
echo json_encode(['summary' => ['applied' => count($stages)], 'stages' => [], 'skipped_stages' => $skip !== '' ? [$skip => $reason] : []]), "\n";
exit(0);
PHP;
    $contract = "<?php\n// test stand-in for the kernel's upgrade command contract\nconst X = '[no-tests]" . ($knowsSkip ? '[skip-stage:*][reason:]' : '') . "';\n";
    $common = ['bin/php/upgrade.php' => $upgrade, 'bin/php/upgradestatus.php' => $status,
        'kernel/private/classes/commands/upgradebase.php' => $contract];
    t_fake_release($rel, 'v6.0.14', 'tag', '6.0.14', $common + ['kernel/edited.php' => "<?php // 14\n"]);
    t_fake_release($rel, 'v6.0.15', 'tag', '6.0.15', $common + ['kernel/edited.php' => "<?php // 15\n"]);
    $env = ['XNE_STATE_DIR' => $s . '/state', 'XNE_CACHE_DIR' => $s . '/cache', 'XNE_SOURCES' => 'local', 'XNE_LOCAL_SOURCE' => $rel, 'XNE_CONF' => $s . '/none.conf'];
    $root = t_install_from($rel, 'v6.0.14', $s . '/site', '6.0.14');
    return [$s, $root, $env];
}

return [
    'skipStageArgs: --skip-stage=libraries with the reason, only to a kernel that knows it and only when the stage is skipped' => static function (): void {
        $K = \Xne\Client\Kernel::class;
        t_same(['--skip-stage=libraries', '--reason=extensions are git checkouts'], $K::skipStageArgs(true, ['database', 'scripts'], true, ' extensions are git checkouts '));
        t_same([], $K::skipStageArgs(false, ['database', 'scripts'], true, 'x'), 'an older kernel never gets the option');
        t_same([], $K::skipStageArgs(true, ['database', 'scripts'], false, 'x'), 'the libraries stage is not skipped');
        t_same([], $K::skipStageArgs(true, ['libraries', 'database'], true, 'x'), 'the libraries stage runs in this run');
        t_same([], $K::skipStageArgs(true, ['database'], true, '  '), 'never without a reason');
        $s = t_scratch('skipcontract');
        \Xne\Fs::atomicWrite($s . '/kernel/private/classes/commands/upgradebase.php', "<?php // '[no-tests][skip-stage:*][reason:]'\n");
        t_true($K::supportsSkipStage($s));
        \Xne\Fs::atomicWrite($s . '/kernel/private/classes/commands/upgradebase.php', "<?php // '[no-tests][code-applied:]'\n");
        t_true(!$K::supportsSkipStage($s));
    },
    '--skip-stage: only libraries, and only with a reason (usage errors)' => static function (): void {
        [, $root, $env] = t_skip_world('skipusage', true);
        [$x, , , $j] = t_xne(['plan', '--root=' . $root, '--skip-stage=database', '--reason=x', '--json'], $env);
        t_same(2, $x, json_encode($j));
        [$x, , , $j] = t_xne(['plan', '--root=' . $root, '--skip-stage=libraries', '--json'], $env);
        t_same(2, $x, json_encode($j));
        t_true(strpos((string) $j['result']['error'], '--reason') !== false, (string) $j['result']['error']);
    },
    'libraries=skip without a reason is blocked on a kernel that records skips; the plan names the skip' => static function (): void {
        [, $root, $env] = t_skip_world('skipplan', true);
        [$x, , , $j] = t_xne(['plan', '--root=' . $root, '--set', 'libraries=skip', '--json'], $env);
        t_same(3, $x, json_encode($j));
        t_true((bool) preg_grep('/without a reason/', $j['result']['blocked']), json_encode($j['result']['blocked']));
        [$x, , $err, $j] = t_xne(['plan', '--root=' . $root, '--skip-stage=libraries', '--reason=extensions are git checkouts', '--json'], $env);
        t_same(0, $x, $err);
        $db = $j['result']['database'];
        t_same(['stage' => 'libraries', 'reason' => 'extensions are git checkouts'], $db['skip_stage']);
        t_true(strpos($db['kernel_command'], escapeshellarg('--skip-stage=libraries') . ' ' . escapeshellarg('--reason=extensions are git checkouts')) !== false, $db['kernel_command']);
        t_same(['database', 'scripts'], $db['stages']);
    },
    'upgrade with the libraries stage skipped on purpose: the kernel gets the skip and its reason, the later stages run' => static function (): void {
        [, $root, $env] = t_skip_world('skipup', true);
        [$x, $out, $err, $j] = t_xne(['upgrade', '--root=' . $root, '--skip-stage=libraries', '--reason=extensions are git checkouts', '--json'], $env);
        t_same(0, $x, $out . $err);
        $argv = (array) json_decode((string) file_get_contents($root . '/var/upgrade-argv.json'), true);
        t_true(in_array('--skip-stage=libraries', $argv, true) && in_array('--reason=extensions are git checkouts', $argv, true), json_encode($argv));
        t_true((bool) preg_grep('/^libraries stage skipped on purpose: extensions are git checkouts$/', $j['result']['steps']), json_encode($j['result']['steps']));
        $pdo = new PDO('sqlite:' . $root . '/var/storage/sqlite3/test.db');
        t_same('6.0.15stable', $pdo->query("SELECT value FROM ezsite_data WHERE name='ezpublish-version'")->fetchColumn());
    },
    'an older kernel never gets --skip-stage: it refuses as before and xne rolls back' => static function (): void {
        [, $root, $env] = t_skip_world('skipold', false);
        $tree = t_tree($root);
        [$x, , $err, $j] = t_xne(['upgrade', '--root=' . $root, '--skip-stage=libraries', '--reason=x', '--json'], $env);
        t_same(1, $x, $err);
        t_true($j['result']['rolled_back'] === true, json_encode($j['result']));
        t_true(!preg_grep('/^--skip-stage/', (array) json_decode((string) file_get_contents($root . '/var/upgrade-argv.json'), true)), 'no --skip-stage');
        t_same($tree, t_tree($root), 'files back exactly');
    },
];

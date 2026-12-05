<?php
declare(strict_types=1);

// The git method on a checkout that drifted from its HEAD (doc.exponential.earth, 2026-12-04): 809 commits behind
// main, 25 commits of its own (the kernel's migration run records, merged by hand before), and some 6,100 files that
// differ from HEAD because newer and older upstream code had been copied over the checkout outside git, next to a few
// edits of the site's own. xne refused it ("local changes in tracked files", "not a fast-forward", "untracked file ...
// with other content"), and every update by hand broke something else. Now xne sorts the changed files by content:
// upstream copies are brought in line, the site's own edits stay, are kept (Keep[]) or kept aside, the checkout's own
// commits are merged, and a rollback gives back the exact tree it found.

require_once __DIR__ . '/GitMethodTest.php';

/**
 * t_gm_world plus history: the upstream moves on with two more commits (c1, c2) that change
 * design/admin3/images/1x1.gif and kernel/other.php, the release index names c2. The install fetched it, has one
 * commit of its own (a migration run record) and a tree that drifted: the gif and kernel/other.php (untracked) hold
 * c1's content (an upstream copy), bin/php/upgrade.php an edit of the site's own that the target leaves alone.
 * @return array{0: string, 1: string, 2: array<string,string>, 3: string}
 */
function t_gs_world(string $name): array
{
    [$s, $root, $env] = t_gm_world($name);
    $up = $s . '/up';
    file_put_contents($up . '/design/admin3/images/1x1.gif', "GIF89a c1\n");
    file_put_contents($up . '/kernel/other.php', "<?php // c1\n");
    t_gm_git($up, ['commit', '-q', '-am', 'c1'], $s);
    file_put_contents($up . '/design/admin3/images/1x1.gif', "GIF89a\n");
    file_put_contents($up . '/kernel/other.php', "<?php // other in 15\n");
    t_gm_git($up, ['commit', '-q', '-am', 'c2'], $s);
    $sha = trim(t_gm_git($up, ['rev-parse', 'HEAD'], $s)['out']);
    $rel = $env['XNE_LOCAL_SOURCE'];
    $idx = \Xne\Fs::readJson($rel . '/index.json');
    foreach ($idx as $i => $e) {
        if ($e['ref'] === 'v6.0.15') {
            $idx[$i]['sha'] = $sha;
        }
    }
    \Xne\Fs::writeJson($rel . '/index.json', $idx, 0644);
    t_gm_git($root, ['fetch', '-q', 'origin'], $s);
    // the checkout's own commit: a migration run record
    \Xne\Fs::mkdir($root . '/migrations/runs');
    file_put_contents($root . '/migrations/runs/20261104-123732.log', "applied 1\n");
    t_gm_git($root, ['add', 'migrations/runs/20261104-123732.log'], $s);
    t_gm_git($root, ['commit', '-q', '-m', 'Updated: Migration run 20261104-123732 in default: 1 applied'], $s);
    // the drift
    file_put_contents($root . '/design/admin3/images/1x1.gif', "GIF89a c1\n");
    file_put_contents($root . '/kernel/other.php', "<?php // c1\n");
    file_put_contents($root . '/bin/php/upgrade.php', file_get_contents($root . '/bin/php/upgrade.php') . "// the site's own\n");
    $env['XNE_GIT_IDENTITY'] = 'Test Site <site@example.com>';
    return [$s, $root, $env, $sha];
}

return [
    'plan: upstream copies, the site\'s own edit and own commits are sorted, nothing blocks' => static function (): void {
        [, $root, $env] = t_gs_world('gsplan');
        [$x, , $err, $j] = t_xne(['plan', '--root=' . $root, '--method=git', '--json'], $env);
        t_same(0, $x, $err . json_encode($j['result']['blocked'] ?? null));
        $g = $j['result']['git'];
        t_true($g['merge'] === true, 'merged: the own commit changes only migrations/runs/');
        t_same(1, $g['own_commit_paths']);
        t_same(['target' => 0, 'upstream' => 1, 'local' => 1], $g['dirty']);
        t_same(['same' => 1, 'stale' => 1, 'differ' => 0], $g['untracked']);
        t_same(['bin/php/upgrade.php'], $g['local']['left']);
    },
    'upgrade: merge, upstream copies in line, the own edit stays; rollback gives back the exact tree and HEAD' => static function (): void {
        [, $root, $env, $sha] = t_gs_world('gsup');
        $git = new \Xne\Method\Git($root);
        $before = $git->head();
        $tree = t_tree($root);
        [$x, $out, $err, $j] = t_xne(['upgrade', '--root=' . $root, '--method=git', '--json'], $env);
        t_same(0, $x, $out . $err);
        t_true($git->isAncestor($sha, 'HEAD'), 'the target is in HEAD');
        t_true($git->isAncestor($before, 'HEAD'), 'the own commit is in HEAD');
        t_same('Test Site <site@example.com>', trim($git->git(['log', '-1', '--format=%an <%ae>'])['out']));
        t_same("GIF89a\n", file_get_contents($root . '/design/admin3/images/1x1.gif'));
        t_same("<?php // other in 15\n", file_get_contents($root . '/kernel/other.php'));
        t_same("applied 1\n", file_get_contents($root . '/migrations/runs/20261104-123732.log'));
        t_same("// the site's own\n", substr((string) file_get_contents($root . '/bin/php/upgrade.php'), -18), 'the own edit stays');
        t_same(' M bin/php/upgrade.php', rtrim($git->git(['status', '--porcelain', '--untracked-files=no'])['out']), 'only the own edit differs from HEAD');
        t_true((bool) preg_grep('/^git merge /', $j['result']['steps']), json_encode($j['result']['steps']));
        // a second run: nothing to do, no backup
        [$x2, $out2, $err2, $j2] = t_xne(['upgrade', '--root=' . $root, '--method=git', '--json'], $env);
        t_same(0, $x2, $out2 . $err2);
        t_true(!empty($j2['result']['up_to_date']), 'up to date: ' . json_encode($j2['result']));
        [$x3, , , $j3] = t_xne(['backups', '--root=' . $root, '--json'], $env);
        t_same(0, $x3);
        t_same(1, count($j3['result']['backups'] ?? $j3['result']), 'one backup, from the first run');
        // the rollback
        [$x4, , $err4] = t_xne(['rollback', '--root=' . $root, '--json'], $env);
        t_same(0, $x4, $err4);
        t_same($before, $git->head(), 'HEAD back');
        t_same($tree, t_tree($root), 'the drifted tree back exactly (upstream copies, untracked copies, the own edit)');
    },
    'a failure after the files rolls the merge and the normalized files back' => static function (): void {
        [, $root, $env] = t_gs_world('gsfail');
        $git = new \Xne\Method\Git($root);
        $before = $git->head();
        $tree = t_tree($root);
        [$x, , $err, $j] = t_xne(['upgrade', '--root=' . $root, '--method=git', '--json'], $env + ['XNE_TEST_FAIL_AFTER' => 'files']);
        t_same(1, $x, $err);
        t_true($j['result']['rolled_back'] === true, json_encode($j['result']));
        t_same($before, $git->head());
        t_same($tree, t_tree($root), 'files back exactly');
    },
    'the site\'s own edit the target changes: blocked, kept aside with git_local_edits=aside, kept with Keep[]' => static function (): void {
        // kernel/common/x.php: "kernel 6.0.14" in HEAD, "kernel 6.0.15" in the target
        $own = "<?php // kernel 6.0.14, patched by the site\n";
        [, $root, $env] = t_gs_world('gslocal');
        file_put_contents($root . '/kernel/common/x.php', $own);
        [$x, , , $j] = t_xne(['plan', '--root=' . $root, '--method=git', '--json'], $env);
        t_same(3, $x, json_encode($j['result']['blocked'] ?? null));
        t_true((bool) preg_grep("#own edit of kernel/common/x\.php is changed by the target#", $j['result']['blocked']), json_encode($j['result']['blocked']));
        // Keep[]: the site's version stays, flagged skip-worktree
        [$x2, $out2, $err2] = t_xne(['upgrade', '--root=' . $root, '--method=git', '--json'], $env + ['XNE_KEEP' => 'kernel/common/x.php']);
        t_same(0, $x2, $out2 . $err2);
        t_same($own, file_get_contents($root . '/kernel/common/x.php'));
        t_true(in_array('kernel/common/x.php', (new \Xne\Method\Git($root))->skipWorktree(), true), 'skip-worktree');
        // aside: replaced, a copy in kept/
        [, $root3, $env3] = t_gs_world('gsaside');
        file_put_contents($root3 . '/kernel/common/x.php', $own);
        [$x3, $out3, $err3, $j3] = t_xne(['upgrade', '--root=' . $root3, '--method=git', '--json'], $env3 + ['XNE_GIT_LOCAL_EDITS' => 'aside']);
        t_same(0, $x3, $out3 . $err3);
        t_same("<?php // kernel 6.0.15\n", file_get_contents($root3 . '/kernel/common/x.php'));
        t_same(['kernel/common/x.php'], $j3['result']['kept_aside']);
        t_same($own, file_get_contents($j3['result']['backup']['dir'] . '/kept/kernel/common/x.php'));
    },
    'own files behind a folder link out of the install stay where they are; the rest is kept and given back' => static function (): void {
        // a hosted install, 2026-12-04: migrations/runs and migrations/status link to ../../arc/state/site/migrations/*,
        // their tracked files and composer.json are skip-worktree. The move lifted the flags, moved composer.json into
        // the backup and then refused the first linked file, outside try/finally: composer.json stayed missing, the
        // flags lifted, and the rollback refused the same way.
        [$s, $root, $env, $sha] = t_gs_world('gslinkout');
        $state = $s . '/arc/state/site/migrations';
        \Xne\Fs::mkdir($state);
        rename($root . '/migrations/runs', $state . '/runs');
        symlink($state . '/runs', $root . '/migrations/runs');
        t_true(is_file($root . '/migrations/runs/20261104-123732.log'), 'the record is reached through the link');
        // a site's own tracked file the target changes, kept with skip-worktree (as composer.json)
        $own = "<?php // kernel 6.0.14, patched by the site\n";
        file_put_contents($root . '/kernel/common/x.php', $own);
        $git = new \Xne\Method\Git($root);
        $git->git(['update-index', '--skip-worktree', '--', 'kernel/common/x.php', 'migrations/runs/20261104-123732.log']);
        $flags = $git->skipWorktree();
        sort($flags);
        $before = $git->head();
        [$x, $out, $err, $j] = t_xne(['upgrade', '--root=' . $root, '--method=git', '--json'], $env);
        t_same(0, $x, $out . $err . json_encode($j['result']['error'] ?? null));
        t_true($git->isAncestor($sha, 'HEAD'), 'the target is in HEAD');
        t_same($own, file_get_contents($root . '/kernel/common/x.php'), 'the own file is back');
        t_true(is_link($root . '/migrations/runs'), 'the folder link stays');
        t_same("applied 1\n", file_get_contents($state . '/runs/20261104-123732.log'), 'the linked record untouched');
        $after = $git->skipWorktree();
        sort($after);
        t_same($flags, $after, 'the skip-worktree flags are set again');
        // and the rollback goes through the same way, and sets a flag an older xne's failed move had lifted again
        $git->git(['update-index', '--no-skip-worktree', '--', 'migrations/runs/20261104-123732.log']);
        [$x2, , $err2] = t_xne(['rollback', '--root=' . $root, '--shared=write', '--json'], $env);
        t_same(0, $x2, $err2);
        t_same($before, $git->head(), 'HEAD back');
        t_true(in_array('migrations/runs/20261104-123732.log', $git->skipWorktree(), true), 'the linked record flagged again');
        t_same($own, file_get_contents($root . '/kernel/common/x.php'));
        t_same("applied 1\n", file_get_contents($state . '/runs/20261104-123732.log'));
    },
    'tracked files behind a folder link without the flag: flagged, the merge goes through, the rollback too' => static function (): void {
        // a hosted install, 2026-12-04: the whole migrations folder links to ../../arc/<site>/site/migrations and
        // its run records were never flagged; git took them for deleted and the merge failed ("is beyond a symbolic
        // link ... stash failed")
        [$s, $root, $env, $sha] = t_gs_world('gsbeyond');
        $state = $s . '/arc/site';
        \Xne\Fs::mkdir($state);
        rename($root . '/migrations', $state . '/migrations');
        symlink($state . '/migrations', $root . '/migrations');
        $git = new \Xne\Method\Git($root);
        t_same(['migrations/runs/20261104-123732.log'], $git->beyondLinks());
        $before = $git->head();
        [$x, $out, $err, $j] = t_xne(['upgrade', '--root=' . $root, '--method=git', '--json'], $env);
        t_same(0, $x, $out . $err . json_encode($j['result']['error'] ?? null));
        t_true($git->isAncestor($sha, 'HEAD'), 'the target is in HEAD');
        t_true(is_link($root . '/migrations'), 'the folder link stays');
        t_same("applied 1\n", file_get_contents($state . '/migrations/runs/20261104-123732.log'));
        t_true(in_array('migrations/runs/20261104-123732.log', $git->skipWorktree(), true), 'flagged');
        [$x2, , $err2] = t_xne(['rollback', '--root=' . $root, '--shared=write', '--json'], $env);
        t_same(0, $x2, $err2);
        t_same($before, $git->head(), 'HEAD back');
        t_same("applied 1\n", file_get_contents($state . '/migrations/runs/20261104-123732.log'));
    },
    'a mode-only change of a file the target changes does not stop the merge' => static function (): void {
        // a hosted install, 2026-12-04: settings/viewcache.ini and two templates were chmod 755 with HEAD's
        // content. The sorting leaves mode changes out (core.fileMode=false), the merge did not: "Your local changes
        // to the following files would be overwritten by merge"
        if (DIRECTORY_SEPARATOR === '\\') {
            t_true(true, 'no file modes on Windows; skipped');
            return;
        }
        [, $root, $env, $sha] = t_gs_world('gsmode');
        chmod($root . '/kernel/common/x.php', 0755);
        $git = new \Xne\Method\Git($root);
        $before = $git->head();
        [$x, $out, $err, $j] = t_xne(['upgrade', '--root=' . $root, '--method=git', '--json'], $env);
        t_same(0, $x, $out . $err . json_encode($j['result']['error'] ?? null));
        t_true($git->isAncestor($sha, 'HEAD'), 'the target is in HEAD');
        t_same("<?php // kernel 6.0.15\n", file_get_contents($root . '/kernel/common/x.php'));
        [$x2, , $err2] = t_xne(['rollback', '--root=' . $root, '--json'], $env);
        t_same(0, $x2, $err2);
        t_same($before, $git->head(), 'HEAD back');
    },
    'a file patch over a git checkout is refused (trap filepatch-on-git)' => static function (): void {
        [, $root, $env] = t_gm_world('gsfpgit');
        [$x, , , $j] = t_xne(['plan', '--root=' . $root, '--method=filepatch', '--json'], $env);
        t_same(3, $x, json_encode($j['result']['blocked'] ?? null));
        t_true((bool) preg_grep('/^trap filepatch-on-git: /', $j['result']['blocked']), json_encode($j['result']['blocked']));
        [, , , $j2] = t_xne(['plan', '--root=' . $root, '--method=filepatch', '--accept=filepatch-on-git', '--json'], $env);
        t_true(!preg_grep('/filepatch-on-git/', $j2['result']['blocked']), json_encode($j2['result']['blocked']));
    },
    'own commits that change other files are no merge' => static function (): void {
        [$s, $root, $env] = t_gs_world('gsforeign');
        file_put_contents($root . '/index.php', "<?php // a fix of the site's own\n");
        t_gm_git($root, ['commit', '-q', '-am', 'a fix'], $s);
        [$x, , , $j] = t_xne(['plan', '--root=' . $root, '--method=git', '--json'], $env);
        t_same(3, $x);
        t_true((bool) preg_grep('#change files outside the site\'s own paths.*index\.php#', $j['result']['blocked']), json_encode($j['result']['blocked']));
    },
    'a staged file and a file missing from the tree are brought in line and given back by the rollback' => static function (): void {
        [$s, $root, $env, $sha] = t_gs_world('gsstaged');
        // kernel/other.php staged with c1's content (an agent's "git add" of an upstream copy), robots.txt's neighbour removed
        t_gm_git($root, ['add', 'kernel/other.php'], $s);
        unlink($root . '/bin/php/upgradestatus.php');
        $git = new \Xne\Method\Git($root);
        $tree = t_tree($root);
        [$x, , , $j] = t_xne(['plan', '--root=' . $root, '--method=git', '--json'], $env);
        // upgradestatus.php is the same in the target: a removal the target does not share is the site's own edit, left
        t_same(0, $x, json_encode($j['result']['blocked'] ?? null));
        $left = $j['result']['git']['local']['left'];
        sort($left);
        t_same(['bin/php/upgrade.php', 'bin/php/upgradestatus.php'], $left);
        [$x2, $out2, $err2] = t_xne(['upgrade', '--root=' . $root, '--method=git', '--json'], $env);
        t_same(0, $x2, $out2 . $err2);
        t_same("<?php // other in 15\n", file_get_contents($root . '/kernel/other.php'));
        t_true($git->isAncestor($sha, 'HEAD'));
        [$x3, , $err3] = t_xne(['rollback', '--root=' . $root, '--json'], $env);
        t_same(0, $x3, $err3);
        t_same($tree, t_tree($root), 'tree back');
    },
    'owner_fix gives root-owned files (not var/) to the owner' => static function (): void {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0 || !function_exists('posix_getpwnam') || !posix_getpwnam('nobody')) {
            t_true(true, 'needs root and the user nobody; skipped');
            return;
        }
        $s = t_scratch('gsowner');
        $root = t_fake_install($s . '/site');
        $nobody = posix_getpwnam('nobody');
        \Xne\Proc::run(['chown', '-R', '-h', 'nobody', $root]);
        \Xne\Fs::mkdir($root . '/doc/eng-us');
        file_put_contents($root . '/doc/eng-us/x.md', "x\n");
        \Xne\Fs::mkdir($root . '/var/cache');
        file_put_contents($root . '/var/cache/root.txt', "root\n");
        symlink('/etc/hostname', $root . '/doc/link');
        $r = \Xne\Client\Owner::fix($root, (int) $nobody['uid'], (int) $nobody['gid']);
        t_true($r['fixed'] >= 3, json_encode($r));
        t_same((int) $nobody['uid'], fileowner($root . '/doc/eng-us/x.md'));
        t_same((int) $nobody['uid'], fileowner($root . '/doc/eng-us'));
        t_same((int) $nobody['uid'], lstat($root . '/doc/link')['uid'], 'the link itself');
        t_same(0, fileowner('/etc/hostname'), 'never what a link points to');
        t_same(0, fileowner($root . '/var/cache/root.txt'), 'var/ left out');
    },
    'restart=auto reloads the PHP-FPM of the install\'s pools and restarts its vcc sites' => static function (): void {
        $s = t_scratch('gsserve');
        $root = $s . '/vhosts/example.org/httpdocs';
        \Xne\Fs::mkdir($root);
        \Xne\Fs::mkdir($s . '/vc/sites-enabled');
        file_put_contents($s . '/vc/sites-enabled/vcc-exampleorg-php85-abc.conf', json_encode(['_sites' => ['example.org'],
            'Q' => ['webserver' => ['hosts' => ['example.org' => ['root' => $root]]]]], JSON_UNESCAPED_SLASHES));
        file_put_contents($s . '/vc/sites-enabled/vcc-other-php84-def.conf', json_encode(['_sites' => ['other.org'],
            'Q' => ['webserver' => ['hosts' => ['other.org' => ['root' => $s . '/elsewhere']]]]], JSON_UNESCAPED_SLASHES));
        \Xne\Fs::mkdir($s . '/plesk/php/8.5/etc/php-fpm.d');
        file_put_contents($s . '/plesk/php/8.5/etc/php-fpm.d/example.org.conf', "[example.org]\n");
        $K = \Xne\Client\Kernel::class;
        $saved = $K::$webPaths;
        try {
            $K::$webPaths = ['plesk_system' => "$s/system", 'plesk_php' => "$s/plesk/php", 'velocity' => ["$s/vc/sites-enabled"]];
            t_same(['vcc' => ['example.org'], 'fpm' => ['plesk-php85-fpm' => ['example.org']]], \Xne\Client\Serve::targets($root));
            if (DIRECTORY_SEPARATOR === '\\') {
                return;
            }
            $log = $s . '/calls.log';
            $fake = $s . '/fake.sh';
            // a vcc restart fails while $s/refuse exists (the last-server rule refusing it)
            file_put_contents($fake, "#!/bin/sh\necho \"\$(basename \"\$0\") \$*\" >> " . escapeshellarg($log) . "\n"
                . "if [ \"\$1\" = restart ] && [ -e " . escapeshellarg($s . '/refuse') . " ]; then echo 'refused: the last-server rule' >&2; exit 3; fi\n");
            chmod($fake, 0755);
            symlink($fake, $s . '/systemctl');
            symlink($fake, $s . '/vcc');
            $cfg = new \Xne\Config($s, ['systemctl_cmd' => $s . '/systemctl', 'vcc_cmd' => $s . '/vcc']);
            $steps = \Xne\Client\Serve::restart($cfg, $root);
            t_same(['plesk-php85-fpm reloaded', 'vcc restart example.org'], $steps);
            t_same("systemctl reload plesk-php85-fpm\nvcc restart example.org\n", file_get_contents($log));
            // held: sent to Apache before the files, restarted and returned after them
            unlink($log);
            $h = \Xne\Client\Serve::hold($cfg, $root);
            t_same(['example.org'], $h['held']);
            $steps = \Xne\Client\Serve::restart($cfg, $root, null, $h['held']);
            t_same(['plesk-php85-fpm reloaded', 'vcc restart example.org', 'vcc enable example.org (back on its restarted instance)'], $steps);
            t_same("vcc fallback example.org\nsystemctl reload plesk-php85-fpm\nvcc restart example.org\nvcc enable example.org\n", file_get_contents($log));
            // a refused restart: a held site stays on Apache (a warning), a site that was not held fails the step
            touch($s . '/refuse');
            $steps = \Xne\Client\Serve::restart($cfg, $root, null, ['example.org']);
            t_true(strpos($steps[1], 'WARNING: vcc restart example.org refused or failed, the site stays on Apache') === 0, json_encode($steps));
            t_same(2, count($steps), 'no enable after a refused restart');
            t_throws(\Xne\XneException::class, static function () use ($cfg, $root): void {
                \Xne\Client\Serve::restart($cfg, $root);
            });
        } finally {
            $K::$webPaths = $saved;
        }
    },
];

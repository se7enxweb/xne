<?php
declare(strict_types=1);

// The git method on a checkout that keeps some tracked files as its own (git's skip-worktree flag: a composer.json
// that is a link into a capture's arc/ folder, robots.txt ...) and has untracked files the target tracks. git
// merge --ff-only refused both ("Your local changes to the following files would be overwritten", "untracked
// working tree files would be overwritten"), and xne rolled back (a hosted install, 2026-11-29). Its rollback then
// restored the database although no step had written it, and the restore deadlocked with the live site. And root's
// git left .git/index and the files it wrote owned by root in the site owner's checkout.

/** git in $dir with a fixed identity. @param list<string> $a */
function t_gm_git(string $dir, array $a, string $home): array
{
    $env = ['GIT_AUTHOR_NAME' => 't', 'GIT_AUTHOR_EMAIL' => 't@example.com', 'GIT_COMMITTER_NAME' => 't', 'GIT_COMMITTER_EMAIL' => 't@example.com',
        'HOME' => $home, 'GIT_CONFIG_NOSYSTEM' => '1'];
    $r = \Xne\Proc::run(array_merge(['git', '-c', 'safe.directory=*', '-c', 'core.autocrlf=false', '-C', $dir], $a), null, $env);
    t_same(0, $r['exit'], implode(' ', $a) . ': ' . $r['err']);
    return $r;
}

/**
 * An install that is a git checkout of v6.0.14, its upstream ("origin") one commit ahead with v6.0.15, which
 * changes composer.json and robots.txt and adds kernel/new.php and kernel/other.php. The install keeps
 * composer.json (a link into arc/) and robots.txt as its own (skip-worktree) and has kernel/new.php untracked with
 * the target's content. The release index names the upstream commit, so xne plans the git method to it.
 */
function t_gm_world(string $name, string $untrackedOther = ''): array
{
    $s = t_scratch($name);
    $rel = $s . '/releases';
    $status = "<?php\necho json_encode(['format' => 'exp-upgrade/1', 'stages' => [], 'errors' => [], 'exit' => 0]), \"\\n\";\nexit(0);\n";
    $upgrade = "<?php\n\$pdo = new PDO('sqlite:var/storage/sqlite3/test.db');\n\$pdo->exec(\"UPDATE ezsite_data SET value='6.0.15stable' WHERE name='ezpublish-version'\");\necho json_encode(['summary' => ['applied' => 1], 'stages' => []]), \"\\n\";\nexit(0);\n";
    $kernel = ['bin/php/upgrade.php' => $upgrade, 'bin/php/upgradestatus.php' => $status, 'design/admin3/images/1x1.gif' => "GIF89a\n"];
    $v14 = $kernel + ['composer.json' => "{\"name\": \"se7enxweb/exponential\", \"v\": 14}\n", 'robots.txt' => "# 14\n"];
    $v15 = $kernel + ['composer.json' => "{\"name\": \"se7enxweb/exponential\", \"v\": 15}\n", 'robots.txt' => "# 15\n",
        'kernel/new.php' => "<?php // new in 15\n", 'kernel/other.php' => "<?php // other in 15\n"];
    t_fake_release($rel, 'v6.0.14', 'tag', '6.0.14', $v14);
    t_fake_release($rel, 'v6.0.15', 'tag', '6.0.15', $v15);
    $root = t_install_from($rel, 'v6.0.14', $s . '/site', '6.0.14');
    file_put_contents($root . '/.gitignore', "/var/\n/settings/override/\n");
    t_gm_git($root, ['init', '-q', '-b', 'main'], $s);
    // the files as they are on every platform (a Windows runner's core.autocrlf=true would rewrite them on checkout)
    t_gm_git($root, ['config', 'core.autocrlf', 'false'], $s);
    t_gm_git($root, ['add', '-A'], $s);
    t_gm_git($root, ['commit', '-q', '-m', 'v6.0.14'], $s);
    // the upstream: a clone moved to v6.0.15
    t_gm_git($s, ['clone', '-q', '-c', 'core.autocrlf=false', $root, $s . '/up'], $s);
    $up = $s . '/up';
    \Xne\Tar::read($rel . '/v6.0.15.tar.gz', static function (array $e, $data) use ($up): void {
        $p = substr($e['name'], (int) strpos($e['name'], '/') + 1);
        if ($e['type'] === 'file' && $p !== '') {
            \Xne\Fs::mkdir(dirname($up . '/' . $p));
            $data->copyTo($up . '/' . $p);
        }
    });
    t_gm_git($up, ['add', '-A'], $s);
    t_gm_git($up, ['commit', '-q', '-m', 'v6.0.15'], $s);
    $sha = trim(t_gm_git($up, ['rev-parse', 'HEAD'], $s)['out']);
    t_gm_git($root, ['remote', 'add', 'origin', $up], $s);
    // the release index names the upstream's commit for v6.0.15
    $idx = \Xne\Fs::readJson($rel . '/index.json');
    foreach ($idx as $i => $e) {
        if ($e['ref'] === 'v6.0.15') {
            $idx[$i]['sha'] = $sha;
        }
    }
    \Xne\Fs::writeJson($rel . '/index.json', $idx, 0644);
    // the site's own files: composer.json is a link into arc/, robots.txt its own text
    \Xne\Fs::mkdir($s . '/arc');
    file_put_contents($s . '/arc/composer.json', "{\"name\": \"se7enxweb/exponential\", \"site\": true}\n");
    unlink($root . '/composer.json');
    symlink($s . '/arc/composer.json', $root . '/composer.json');
    file_put_contents($root . '/robots.txt', "# the site's own\n");
    t_gm_git($root, ['update-index', '--skip-worktree', 'composer.json', 'robots.txt'], $s);
    // an untracked file the target tracks, already with the target's content (and optionally one with other content)
    file_put_contents($root . '/kernel/new.php', "<?php // new in 15\n");
    if ($untrackedOther !== '') {
        file_put_contents($root . '/kernel/other.php', $untrackedOther);
    }
    $env = ['XNE_STATE_DIR' => $s . '/state', 'XNE_CACHE_DIR' => $s . '/cache', 'XNE_SOURCES' => 'local', 'XNE_LOCAL_SOURCE' => $rel,
        'XNE_CONF' => $s . '/none.conf', 'HOME' => $s];
    return [$s, $root, $env, $sha];
}

return [
    'plan: the site\'s own files the move changes are listed, untracked files with the target\'s content are accepted' => static function (): void {
        [, $root, $env, $sha] = t_gm_world('gmplan');
        t_gm_git($root, ['fetch', '-q', 'origin'], dirname($root));
        [$x, , $err, $j] = t_xne(['plan', '--root=' . $root, '--method=git', '--json'], $env);
        t_same(0, $x, $err . json_encode($j['result']['blocked'] ?? null));
        $g = $j['result']['git'];
        t_same(['composer.json', 'robots.txt'], $g['skip_worktree']);
        t_same(['composer.json', 'robots.txt'], $g['kept_own']);
        t_same(['kernel/new.php'], $g['untracked_same']);
        t_same($sha, $j['result']['target']['sha']);
    },
    'plan: an untracked file the target tracks with other content blocks' => static function (): void {
        [, $root, $env] = t_gm_world('gmblock', "<?php // the site's own other\n");
        t_gm_git($root, ['fetch', '-q', 'origin'], dirname($root));
        [$x, , , $j] = t_xne(['plan', '--root=' . $root, '--method=git', '--json'], $env);
        t_same(3, $x, json_encode($j['result']['blocked'] ?? null));
        t_true((bool) preg_grep('#kernel/other\.php is tracked by the target with other content#', $j['result']['blocked']), json_encode($j['result']['blocked']));
    },
    'upgrade: the fast-forward keeps the site\'s own files (link and flag) and tracks the untracked one; rollback gives all back' => static function (): void {
        [$s, $root, $env, $sha] = t_gm_world('gmup');
        $tree = t_tree($root);
        $db = t_db($root);
        [$x, $out, $err, $j] = t_xne(['upgrade', '--root=' . $root, '--method=git', '--json'], $env);
        t_same(0, $x, $out . $err);
        $git = new \Xne\Method\Git($root);
        t_same($sha, $git->head());
        t_true(PHP_OS_FAMILY === 'Windows' || is_link($root . '/composer.json') && readlink($root . '/composer.json') === $s . '/arc/composer.json', 'composer.json is still the link into arc/');
        t_same("{\"name\": \"se7enxweb/exponential\", \"site\": true}\n", file_get_contents($s . '/arc/composer.json'), 'arc/ untouched');
        t_same("# the site's own\n", file_get_contents($root . '/robots.txt'));
        t_same(['composer.json', 'robots.txt'], $git->skipWorktree(), 'the flag is set again');
        t_same('', trim($git->git(['status', '--porcelain', '--untracked-files=no'])['out']), 'clean');
        t_same('', trim($git->git(['status', '--porcelain', '--', 'kernel/new.php'])['out']), 'kernel/new.php is tracked now');
        t_true((bool) preg_grep("/^the site's own files kept \(skip-worktree\): composer.json, robots.txt$/", $j['result']['steps']), json_encode($j['result']['steps']));
        [$x2, , $err2] = t_xne(['rollback', '--root=' . $root, '--json'], $env);
        t_same(0, $x2, $err2);
        t_same($tree, t_tree($root), 'files back exactly (links, the site\'s own files and the untracked file)');
        t_same($db, t_db($root), 'database back exactly');
        t_same(['composer.json', 'robots.txt'], $git->skipWorktree(), 'the flag survives the rollback');
        t_same("?? kernel/new.php", trim($git->git(['status', '--porcelain', '--', 'kernel/new.php'])['out']), 'untracked again');
    },
    'upgrade: a site\'s own file the move leaves alone (missing or changed) is no health failure' => static function (): void {
        // a hosted install (2026-11-29): a trimmed design/admin3 and a site's own .autoloadignore, both skip-worktree and both
        // the same in the old and the new release, failed the health check ("65 kernel file(s) differ from
        // share/filelist.md5") and the upgrade rolled back
        [$s, $root, $env, $sha] = t_gm_world('gmownall');
        unlink($root . '/design/admin3/images/1x1.gif');
        file_put_contents($root . '/bin/php/upgradestatus.php', file_get_contents($root . '/bin/php/upgradestatus.php') . "// the site's own\n");
        t_gm_git($root, ['update-index', '--skip-worktree', 'design/admin3/images/1x1.gif', 'bin/php/upgradestatus.php'], $s);
        [$x, $out, $err, $j] = t_xne(['upgrade', '--root=' . $root, '--method=git', '--json'], $env);
        t_same(0, $x, $out . $err);
        $git = new \Xne\Method\Git($root);
        t_same($sha, $git->head());
        t_true(!file_exists($root . '/design/admin3/images/1x1.gif'), 'the file the site removed stays removed');
        t_true(substr((string) file_get_contents($root . '/bin/php/upgradestatus.php'), -18) === "// the site's own\n", 'the site\'s own text stays');
        t_same(['bin/php/upgradestatus.php', 'composer.json', 'design/admin3/images/1x1.gif', 'robots.txt'], $git->skipWorktree(), 'every flag kept');
        t_true(isset($j['result']['health']['manifest']) && strpos((string) $j['result']['health']['manifest'], 'ok') === 0, json_encode($j['result']['health'] ?? null));
    },
    'a failure before any database step rolls back the files and leaves the database alone' => static function (): void {
        [, $root, $env] = t_gm_world('gmfail');
        $tree = t_tree($root);
        $pdo = new PDO('sqlite:' . $root . '/var/storage/sqlite3/test.db');
        [$x, , $err, $j] = t_xne(['upgrade', '--root=' . $root, '--method=git', '--json'], $env + ['XNE_TEST_FAIL_AFTER' => 'files']);
        t_same(1, $x, $err);
        $r = $j['result'];
        t_true($r['rolled_back'] === true, json_encode($r));
        t_true($r['rollback']['database'] === false, 'the database was not restored');
        t_true(in_array('the database was not restored: no step that writes it had started', $r['steps'], true), json_encode($r['steps']));
        t_same($tree, t_tree($root), 'files back exactly');
        // a write after the backup survives: the database was never restored over it
        $pdo->exec("INSERT INTO ezcontentobject VALUES (3, 'written after the backup', NULL)");
        t_same('written after the backup', $pdo->query('SELECT name FROM ezcontentobject WHERE id = 3')->fetchColumn());
    },
    'root\'s git gives .git and the files it wrote back to the checkout\'s owner' => static function (): void {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0 || !function_exists('posix_getpwnam') || !posix_getpwnam('nobody')) {
            t_true(true, 'needs root and the user nobody; skipped');
            return;
        }
        [, $root, , $sha] = t_gm_world('gmown');
        $nobody = posix_getpwnam('nobody');
        \Xne\Proc::run(['chown', '-R', '-h', 'nobody', $root]);
        $git = new \Xne\Method\Git($root);
        $git->fetch($sha, 'v6.0.15', '');
        \Xne\Fs::mkdir(dirname($root) . '/bk');
        file_put_contents(dirname($root) . '/bk/' . \Xne\Client\Guard::MARKER, "test\n");
        $git->fastForward($sha, $git->keptOwn($sha), ['kernel/new.php'], dirname($root) . '/bk');
        t_same(0, fileowner($root . '/kernel/other.php'), 'root\'s git wrote it as root (the case this covers)');
        $n = $git->giveBack((int) $nobody['uid'], (int) $nobody['gid'], $git->changed('HEAD~1'));
        t_true($n > 0, 'something was given back');
        t_same((int) $nobody['uid'], fileowner($root . '/.git/index'));
        t_same((int) $nobody['uid'], fileowner($root . '/kernel/other.php'));
        t_same((int) $nobody['uid'], fileowner($root . '/kernel/new.php'));
        $left = trim(\Xne\Proc::run(['find', $root . '/.git', '-user', 'root'])['out']);
        t_same('', $left, 'nothing in .git is root\'s');
    },
    'the backup on another file system: the site\'s links stay links through the upgrade, a failed one and the rollback' => static function (): void {
        $shm = '/dev/shm';
        if (!is_dir($shm) || !is_writable($shm) || @stat($shm)['dev'] === @stat(dirname(__DIR__, 2) . '/var')['dev']) {
            t_true(true, 'needs /dev/shm on another file system; skipped');
            return;
        }
        [$s, $root, $env, $sha] = t_gm_world('gmxfs');
        $state = $shm . '/xne-test-' . getmypid() . '-' . bin2hex(random_bytes(3));
        $env['XNE_STATE_DIR'] = $state;
        $tree = t_tree($root);
        // a failure after the files: the rollback must give back the link and its flag
        [$x, , $err, $j] = t_xne(['upgrade', '--root=' . $root, '--method=git', '--json'], $env + ['XNE_TEST_FAIL_AFTER' => 'files']);
        t_same(1, $x, $err);
        t_true($j['result']['rolled_back'] === true, json_encode($j['result']));
        t_true(is_link($root . '/composer.json') && readlink($root . '/composer.json') === $s . '/arc/composer.json', 'the link survives a failed upgrade across file systems');
        t_same($tree, t_tree($root), 'files back exactly');
        // the upgrade itself
        [$x, $out, $err] = t_xne(['upgrade', '--root=' . $root, '--method=git', '--json'], $env);
        t_same(0, $x, $out . $err);
        t_same($sha, (new \Xne\Method\Git($root))->head());
        t_true(is_link($root . '/composer.json') && readlink($root . '/composer.json') === $s . '/arc/composer.json', 'still the link into arc/ after the upgrade');
        t_same("{\"name\": \"se7enxweb/exponential\", \"site\": true}\n", file_get_contents($s . '/arc/composer.json'));
        [$x2, , $err2] = t_xne(['rollback', '--root=' . $root, '--json'], $env);
        t_same(0, $x2, $err2);
        t_same($tree, t_tree($root), 'files back exactly after the rollback');
        t_true(is_link($root . '/composer.json'), 'still a link after the rollback');
        \Xne\Proc::run(['rm', '-rf', $state]);
    },
    'a rollback makes a followed link again when it is gone (backups record where it pointed)' => static function (): void {
        if (PHP_OS_FAMILY === 'Windows') {
            // a capture's arc/ links are a POSIX hosting layout; Windows makes file links only with a special right
            t_true(true, 'skipped on Windows');
            return;
        }
        [$s, $root, $env] = t_gm_world('gmrelink');
        [$x, , $err] = t_xne(['upgrade', '--root=' . $root, '--method=git', '--json'], $env);
        t_same(0, $x, $err);
        // something replaced the link by a plain copy of what it led to
        $content = (string) file_get_contents($root . '/composer.json');
        \Xne\Client\Guard::guardedMoveAside($root, 'composer.json', (string) glob($s . '/state/installs/*/backups/*')[0] . '/test-aside');
        file_put_contents($root . '/composer.json', $content);
        [$x2, , $err2] = t_xne(['rollback', '--root=' . $root, '--json'], $env);
        t_same(0, $x2, $err2);
        t_true(PHP_OS_FAMILY === 'Windows' || is_link($root . '/composer.json') && readlink($root . '/composer.json') === $s . '/arc/composer.json', 'the link is made again');
    },
];

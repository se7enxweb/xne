<?php
declare(strict_types=1);

namespace Xne\Method;

use Xne\Client\Guard;
use Xne\Proc;
use Xne\XneException;

/**
 * git fast-forward for installs that are git checkouts: fetch the target commit from the install's own remote (or
 * from the release source's repository URL), refuse over local changes in tracked files and over anything that is
 * not a fast-forward, then "git merge --ff-only". The rollback is "git reset --keep <the commit before>", which
 * refuses over local changes too. git is needed only for this method.
 */
final class Git
{
    /** @var string */
    private $root;

    public function __construct(string $root)
    {
        $this->root = $root;
    }

    /** @return array{exit: int, out: string, err: string, ms: int, timeout: bool} */
    public function git(array $args, int $timeout = 600): array
    {
        return Proc::run(array_merge(self::command($this->root), $args), null, ['GIT_TERMINAL_PROMPT' => '0', 'LC_ALL' => 'C'], $timeout);
    }

    /**
     * The git command line for the checkout at $root. xne runs as root on an install another user owns (the site's
     * owner), and git refuses such a checkout as "dubious ownership" unless it is a safe.directory: every call then
     * fails, the checkout looks clean and no commit can be fetched. The checkout xne was pointed at is trusted for
     * that one call (-c safe.directory=<its path>), never globally.
     * @return list<string>
     */
    public static function command(string $root): array
    {
        // --no-optional-locks: a read such as git status as root must not rewrite .git/index (it would leave it
        // owned by root in the site owner's checkout)
        $cmd = ['git', '--no-optional-locks'];
        foreach (array_unique([$root, (string) realpath($root)]) as $dir) {
            if ($dir !== '') {
                $cmd[] = '-c';
                $cmd[] = 'safe.directory=' . $dir;
            }
        }
        return array_merge($cmd, ['-C', $root]);
    }

    public function head(): string
    {
        $r = $this->git(['rev-parse', 'HEAD']);
        return trim($r['out']);
    }

    public function has(string $sha): bool
    {
        return $this->git(['cat-file', '-e', $sha . '^{commit}'])['exit'] === 0;
    }

    /** Makes $sha available locally: from the install's remotes first, then from $url. */
    public function fetch(string $sha, string $ref, string $url): void
    {
        if ($sha !== '' && $this->has($sha)) {
            return;
        }
        $remotes = array_filter(explode("\n", trim($this->git(['remote'])['out'])), 'strlen');
        foreach ($remotes as $r) {
            $this->git(['fetch', '--quiet', '--tags', $r], 1800);
            if ($sha !== '' && $this->has($sha)) {
                return;
            }
        }
        if ($url !== '') {
            $x = $this->git(['fetch', '--quiet', $url, $sha !== '' ? $sha : $ref], 1800);
            if ($x['exit'] === 0 && ($sha === '' || $this->has($sha))) {
                return;
            }
        }
        throw new XneException("the commit $ref ($sha) cannot be fetched into the install's git checkout");
    }

    /** @return list<string> problems that refuse a fast-forward to $sha */
    public function check(string $sha): array
    {
        $p = [];
        // rtrim: a porcelain line may start with a space (" M path"), trim() would cut the first path
        $st = rtrim($this->git(['status', '--porcelain', '--untracked-files=no'])['out']);
        if ($st !== '') {
            $p[] = 'local changes in tracked files: ' . implode(', ', array_slice(array_map(static function ($l) {
                return trim(substr($l, 3));
            }, explode("\n", $st)), 0, 10));
        }
        if ($sha !== '' && $this->has($sha) && $this->git(['merge-base', '--is-ancestor', 'HEAD', $sha])['exit'] !== 0) {
            $p[] = 'HEAD has commits the target lacks (not a fast-forward)';
        }
        return $p;
    }

    /** @return list<string> the files that differ between HEAD and $sha */
    public function changed(string $sha): array
    {
        $r = $this->git(['diff', '--name-only', 'HEAD', $sha]);
        return array_values(array_filter(explode("\n", trim($r['out'])), 'strlen'));
    }

    /**
     * The tracked files the site keeps as its own (git's skip-worktree flag: "git update-index --skip-worktree"),
     * such as a composer.json that is a link into a capture's arc/ folder. @return list<string>
     */
    public function skipWorktree(): array
    {
        $out = [];
        foreach (explode("\n", $this->git(['ls-files', '-v'])['out']) as $l) {
            if (strncmp($l, 'S ', 2) === 0) {
                $out[] = substr($l, 2);
            }
        }
        return $out;
    }

    /**
     * The skip-worktree files the move to $sha changes: git refuses to fast-forward over them ("Your local changes to
     * the following files would be overwritten"). fastForward() keeps the site's own version of each.
     * @return list<string>
     */
    public function keptOwn(string $sha): array
    {
        return array_values(array_intersect($this->skipWorktree(), $this->changed($sha)));
    }

    /**
     * Files that are not tracked here but are tracked at $sha and present on disk (git refuses to fast-forward over
     * them: "untracked working tree files would be overwritten"), split by whether their content is already the
     * target's. @return array{same: list<string>, differ: list<string>}
     */
    public function untrackedCollisions(string $sha): array
    {
        $out = ['same' => [], 'differ' => []];
        $added = $this->git(['diff', '--name-only', '--diff-filter=A', '-z', 'HEAD', $sha]);
        foreach (array_filter(explode("\0", $added['out']), 'strlen') as $p) {
            $f = $this->root . '/' . $p;
            if (!is_link($f) && !file_exists($f)) {
                continue;
            }
            $blob = $this->git(['rev-parse', $sha . ':' . $p]);
            $mine = is_link($f) || !is_file($f) ? null : $this->git(['hash-object', '--', $p]);
            $same = $mine !== null && $blob['exit'] === 0 && $mine['exit'] === 0 && trim($blob['out']) === trim($mine['out']);
            $out[$same ? 'same' : 'differ'][] = $p;
        }
        return $out;
    }

    /**
     * git merge --ff-only to $sha. The site's own files ($keep: skip-worktree files the move changes) stay as they
     * are: each is moved into the backup $backupDir (git-own/), the flag is lifted and HEAD's version checked out so
     * that git can move it, then the site's file comes back (what git wrote there goes to git-replaced/) and the flag
     * is set again. Untracked files whose content is already the target's ($same) are moved into git-untracked/ so
     * that git can write them. Nothing is removed; everything moved is in the backup before.
     * @param list<string> $keep @param list<string> $same
     */
    public function fastForward(string $sha, array $keep = [], array $same = [], string $backupDir = ''): void
    {
        if ($same !== [] && $backupDir === '') {
            throw new XneException('the untracked files git would write need a backup to wait in');
        }
        $this->aroundOwn($keep, $backupDir, function () use ($sha, $same, $backupDir): void {
            foreach ($same as $p) {
                Guard::guardedMoveAside($this->root, $p, $backupDir . '/git-untracked');
            }
            $r = $this->git(['merge', '--ff-only', '--quiet', $sha], 1800);
            if ($r['exit'] !== 0) {
                throw new XneException('git merge --ff-only failed: ' . trim($r['err']));
            }
        });
        if ($this->head() !== $sha) {
            throw new XneException('HEAD is not the target after the fast-forward');
        }
    }

    /** git reset --keep to $sha, the site's own files ($keep) kept as fastForward() keeps them. @param list<string> $keep */
    public function resetKeep(string $sha, array $keep = [], string $backupDir = ''): void
    {
        $this->aroundOwn($keep, $backupDir, function () use ($sha): void {
            // stat data of root's or another process's writes would make git take a clean file for a changed one
            $this->git(['update-index', '-q', '--refresh'], 1800);
            $r = $this->git(['reset', '--keep', '--quiet', $sha], 1800);
            if ($r['exit'] !== 0) {
                throw new XneException('git reset --keep failed: ' . trim($r['err']));
            }
        });
    }

    /** Runs $move with the site's own files $keep out of git's way, and puts them back (flag included) after it. */
    private function aroundOwn(array $keep, string $backupDir, callable $move): void
    {
        if ($keep === []) {
            $move();
            return;
        }
        if ($backupDir === '') {
            throw new XneException("the site's own files need a backup to wait in during the git move");
        }
        $this->git(array_merge(['update-index', '--no-skip-worktree', '--'], $keep));
        foreach ($keep as $p) {
            Guard::guardedMoveAside($this->root, $p, $backupDir . '/git-own');
        }
        try {
            $r = $this->git(array_merge(['checkout', 'HEAD', '--'], $keep));
            if ($r['exit'] !== 0) {
                throw new XneException("git checkout of the site's own files failed: " . trim($r['err']));
            }
            $move();
        } finally {
            foreach ($keep as $p) {
                Guard::guardedMoveBack($backupDir . '/git-own', $p, $this->root, $backupDir . '/git-replaced');
            }
            $this->git(array_merge(['update-index', '--skip-worktree', '--'], $keep));
        }
    }

    /**
     * Gives what a git command run as root wrote back to the checkout's owner: every root-owned entry of .git, and
     * each of $paths with its folders up to the checkout. Root's git leaves .git/index and new files owned by root;
     * the owner's next git command, or the web server writing next to them, then fails. @param list<string> $paths
     */
    public function giveBack(int $uid, int $gid, array $paths): int
    {
        if ($uid === 0 || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return 0;
        }
        $n = 0;
        $own = static function (string $f) use ($uid, $gid, &$n): void {
            $st = @lstat($f);
            if (is_array($st) && $st['uid'] === 0) {
                @lchown($f, $uid);
                @lchgrp($f, $gid);
                $n++;
            }
        };
        $gitDir = $this->root . '/.git';
        if (is_dir($gitDir) && !is_link($gitDir)) {
            $own($gitDir);
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($gitDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($it as $f) {
                $own((string) $f);
            }
        }
        foreach ($paths as $p) {
            $f = $this->root . '/' . $p;
            while (strlen($f) > strlen($this->root)) {
                $own($f);
                $f = dirname($f);
            }
        }
        return $n;
    }

    /** The commit of a tag in the checkout ("git revert by tag", owner Q17). */
    public function tagCommit(string $tag): string
    {
        $r = $this->git(['rev-parse', '--verify', '--quiet', $tag . '^{commit}']);
        if ($r['exit'] !== 0) {
            throw \Xne\XneException::usage("no tag $tag in the install's git checkout");
        }
        return trim($r['out']);
    }
}

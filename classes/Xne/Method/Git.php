<?php
declare(strict_types=1);

namespace Xne\Method;

use Xne\Client\Guard;
use Xne\Fs;
use Xne\Proc;
use Xne\XneException;

/**
 * The git method for installs that are git checkouts: fetch the target commit from the install's own remote (or
 * from the release source's repository URL), then move the checkout to it: "git merge --ff-only", or a merge commit
 * when the checkout's own commits change only the site's own paths (the kernel's migration run records). Tracked
 * files that differ from HEAD are sorted by content (analyse()): copies of upstream code are put back and end as the
 * target's, the site's own edits stay, are kept (Keep[]) or kept aside, never lost. The rollback is
 * "git reset --keep <the commit before>" plus the backup's copies. git is needed only for this method.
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
    public function git(array $args, int $timeout = 600, ?string $stdin = null): array
    {
        // literal pathspecs: a path given after "--" is that path, never a glob or a :(magic) pathspec
        return Proc::run(array_merge(self::command($this->root), $args), null, ['GIT_TERMINAL_PROMPT' => '0', 'LC_ALL' => 'C', 'GIT_LITERAL_PATHSPECS' => '1'], $timeout, $stdin);
    }

    /** Runs git once per chunk of paths (a long list would pass the command line limit). @param list<string> $paths */
    private function gitPaths(array $args, array $paths, string $what): void
    {
        foreach (array_chunk($paths, 200) as $chunk) {
            $r = $this->git(array_merge($args, ['--'], $chunk), 1800);
            if ($r['exit'] !== 0) {
                throw new XneException("git $what failed: " . trim($r['err']));
            }
        }
    }

    /** Whether $p is one of $prefixes or inside one of them. @param list<string> $prefixes */
    public static function matches(string $p, array $prefixes): bool
    {
        foreach ($prefixes as $x) {
            $x = rtrim(trim($x), '/');
            if ($x !== '' && ($p === $x || strncmp($p, $x . '/', strlen($x) + 1) === 0)) {
                return true;
            }
        }
        return false;
    }

    /** The options of analyse() from the settings (git_merge, git_own_paths, git_local_edits, keep). @return array<string,mixed> */
    public static function options(\Xne\Config $cfg): array
    {
        return ['own_paths' => $cfg->list('git_own_paths'), 'merge' => $cfg->get('git_merge') !== 'never',
            'local_edits' => $cfg->get('git_local_edits') === 'aside' ? 'aside' : 'block', 'keep' => $cfg->list('keep')];
    }

    public function isAncestor(string $a, string $b): bool
    {
        return $this->git(['merge-base', '--is-ancestor', $a, $b])['exit'] === 0;
    }

    public function mergeBase(string $a, string $b): string
    {
        return trim($this->git(['merge-base', $a, $b])['out']);
    }

    /** path => blob id of every file of the commit $sha. @return array<string,string> */
    public function treeBlobs(string $sha): array
    {
        $r = $this->git(['ls-tree', '-r', '-z', '--full-tree', $sha], 600);
        $out = [];
        foreach (explode("\0", $r['out']) as $e) {
            // "<mode> blob <id>\t<path>"
            $tab = strpos($e, "\t");
            if ($tab === false) {
                continue;
            }
            $f = explode(' ', substr($e, 0, $tab));
            if (($f[1] ?? '') === 'blob') {
                $out[substr($e, $tab + 1)] = (string) $f[2];
            }
        }
        return $out;
    }

    /**
     * Every blob id a file had anywhere in the history up to $sha (both sides of every change, and the tree of $sha):
     * a file whose content is one of them is a copy of the upstream's code (older or newer than HEAD), not the
     * site's own edit. @return array<string,true>
     */
    public function historyBlobs(string $sha): array
    {
        $set = [];
        foreach ($this->treeBlobs($sha) as $id) {
            $set[$id] = true;
        }
        $r = $this->git(['log', '--raw', '--no-abbrev', '--no-renames', '--format=', $sha], 1800);
        foreach (explode("\n", $r['out']) as $l) {
            // ":100644 100644 <old> <new> M\tpath"
            $tab = strpos($l, "\t");
            if ($l === '' || $l[0] !== ':' || $tab === false) {
                continue;
            }
            $f = explode(' ', substr($l, 1, $tab - 1));
            foreach ([$f[2] ?? '', $f[3] ?? ''] as $id) {
                if ($id !== '' && trim($id, '0') !== '') {
                    $set[$id] = true;
                }
            }
        }
        return $set;
    }

    /**
     * The blob id each path would have in git (the filters of .gitattributes applied); null when the path is
     * missing. A link's id is that of its target text, as git stores it. @param list<string> $paths
     * @return array<string,?string>
     */
    public function hashPaths(array $paths): array
    {
        $out = [];
        $files = [];
        foreach ($paths as $p) {
            $f = $this->root . '/' . $p;
            if (is_link($f)) {
                $t = (string) readlink($f);
                $out[$p] = sha1('blob ' . strlen($t) . "\0" . $t);
            } elseif (is_file($f)) {
                $files[] = $p;
            } else {
                $out[$p] = null;
            }
        }
        foreach (array_chunk($files, 2000) as $chunk) {
            $r = $this->git(['hash-object', '--stdin-paths'], 1800, implode("\n", $chunk) . "\n");
            $ids = explode("\n", trim($r['out']));
            if ($r['exit'] !== 0 || count($ids) !== count($chunk)) {
                throw new XneException('git hash-object failed: ' . trim($r['err']));
            }
            foreach ($chunk as $i => $p) {
                $out[$p] = $ids[$i];
            }
        }
        return $out;
    }

    /**
     * Tracked files that differ from HEAD (content, removed, or only added to the index), mode changes left out.
     * @return array<string, array{index: string, work: string}>
     */
    public function dirtyPaths(): array
    {
        $r = $this->git(['-c', 'core.fileMode=false', 'status', '--porcelain=v1', '-z', '--untracked-files=no', '--no-renames'], 1800);
        $out = [];
        foreach (explode("\0", $r['out']) as $e) {
            if (strlen($e) > 3) {
                $out[substr($e, 3)] = ['index' => $e[0], 'work' => $e[1]];
            }
        }
        return $out;
    }

    /**
     * What a move of this checkout to $sha meets, and what the upgrade does about each:
     *   history   ff (HEAD is an ancestor of $sha) or merge (HEAD has commits of its own: allowed when they change only
     *             the site's own paths, $o['own_paths'], such as the kernel's migration run records, and $o['merge'])
     *   dirty     every tracked file that differs from HEAD, by what its content is: "target" (already the target's),
     *             "upstream" (a copy of some upstream version, older or newer than HEAD: code copied in outside git),
     *             or "local" (the site's own edit). Target and upstream copies are put back to HEAD before the move
     *             (normalize; they are in the backup) and end as the target's. A local edit the target leaves alone
     *             stays as it is ("left"); one in $o['keep'] stays the site's ("keep", skip-worktree after the move);
     *             one the target changes is kept aside in the backup and replaced ("aside") when $o['local_edits'] is
     *             aside, else the move is refused.
     *   untracked untracked files the target adds: "same" (already the target's) and "stale" (an upstream copy) wait in
     *             the backup while git writes them; "differ" is the site's own and refuses the move (kept aside with
     *             local_edits=aside)
     * @param array{own_paths?: list<string>, merge?: bool, local_edits?: string, keep?: list<string>} $o
     * @return array<string,mixed>
     */
    public function analyse(string $sha, array $o = []): array
    {
        $own = (array) ($o['own_paths'] ?? []);
        $keepList = (array) ($o['keep'] ?? []);
        $aside = ($o['local_edits'] ?? 'block') === 'aside';
        $a = ['ff' => true, 'merge' => false, 'base' => '', 'own_commit_paths' => [], 'foreign_commit_paths' => [],
            'dirty' => ['target' => [], 'upstream' => [], 'local' => []], 'normalize' => [], 'absent' => [], 'keep' => [], 'aside' => [], 'left' => [],
            'untracked' => ['same' => [], 'stale' => [], 'differ' => []], 'untracked_aside' => [], 'problems' => []];
        $head = $this->head();
        $base = $head;
        if (!$this->isAncestor($head, $sha)) {
            $a['ff'] = false;
            $base = $this->mergeBase($head, $sha);
            if ($base === '') {
                $a['problems'][] = 'HEAD and the target have no common history';
                return $a;
            }
            foreach (array_filter(explode("\n", trim($this->git(['diff', '--name-only', '--no-renames', $base, $head])['out'])), 'strlen') as $p) {
                $a[self::matches($p, $own) ? 'own_commit_paths' : 'foreign_commit_paths'][] = $p;
            }
            if ($a['foreign_commit_paths'] !== []) {
                $a['problems'][] = 'HEAD has commits the target lacks that change files outside the site\'s own paths (' . implode(', ', $own) . '): '
                    . implode(', ', array_slice($a['foreign_commit_paths'], 0, 10)) . ' (not a fast-forward)';
            } elseif (empty($o['merge'])) {
                $a['problems'][] = 'HEAD has commits the target lacks (not a fast-forward; git_merge=never)';
            } else {
                $a['merge'] = true;
            }
        }
        $a['base'] = $base;
        // the files the move writes: what the target changed since the common commit
        $moved = array_flip(array_filter(explode("\n", trim($this->git(['diff', '--name-only', '--no-renames', $base, $sha])['out'])), 'strlen'));
        $tgt = null;
        $hist = null;
        $dirty = $this->dirtyPaths();
        if ($dirty !== []) {
            $tgt = $this->treeBlobs($sha);
            $headTree = $this->treeBlobs('HEAD');
            $hist = $this->historyBlobs($sha);
            foreach ($this->hashPaths(array_keys($dirty)) as $p => $id) {
                if ($id === null) {
                    $a['absent'][] = $p;
                }
                if ($id !== null && isset($tgt[$p]) && $tgt[$p] === $id) {
                    $kind = 'target';
                } elseif ($id === null ? !isset($tgt[$p]) : isset($hist[$id])) {
                    $kind = 'upstream';
                } else {
                    $kind = 'local';
                }
                $a['dirty'][$kind][] = $p;
                if ($kind !== 'local') {
                    $a['normalize'][] = $p;
                } elseif (self::matches($p, $keepList) && isset($headTree[$p])) {
                    $a['keep'][] = $p;
                } elseif (!isset($moved[$p]) && isset($headTree[$p])) {
                    $a['left'][] = $p;
                } elseif ($aside) {
                    $a['aside'][] = $p;
                    $a['normalize'][] = $p;
                } else {
                    $a['problems'][] = "the site's own edit of $p is changed by the target: keep it (Keep[]) or let xne keep it aside in the backup (git_local_edits=aside)";
                }
            }
        }
        // untracked files the target adds
        $present = [];
        foreach (array_filter(explode("\0", $this->git(['diff', '--name-only', '--diff-filter=A', '--no-renames', '-z', $base, $sha])['out']), 'strlen') as $p) {
            if (!isset($dirty[$p]) && (is_link($this->root . '/' . $p) || file_exists($this->root . '/' . $p))) {
                $present[] = $p;
            }
        }
        if ($present !== []) {
            $tgt = $tgt ?? $this->treeBlobs($sha);
            foreach ($this->hashPaths($present) as $p => $id) {
                if ($id !== null && isset($tgt[$p]) && $tgt[$p] === $id) {
                    $a['untracked']['same'][] = $p;
                    continue;
                }
                $hist = $hist ?? $this->historyBlobs($sha);
                if ($id !== null && isset($hist[$id])) {
                    $a['untracked']['stale'][] = $p;
                } else {
                    $a['untracked']['differ'][] = $p;
                    if ($aside) {
                        $a['aside'][] = $p;
                    } else {
                        $a['problems'][] = "the untracked file $p is tracked by the target with other content: move it out of the install or commit it (or git_local_edits=aside)";
                    }
                }
            }
            $a['untracked_aside'] = array_values(array_merge($a['untracked']['same'], $a['untracked']['stale'], $aside ? $a['untracked']['differ'] : []));
        }
        return $a;
    }

    /**
     * Puts the given tracked files back to HEAD (index and work tree), so that git can move them: every one is in the
     * backup before (their copies come back on a rollback). A file only added to the index (not in HEAD) is taken out
     * of the index and moved into the backup ($backupDir/git-dirty). @param list<string> $paths
     */
    public function normalize(array $paths, string $backupDir): void
    {
        if ($paths === []) {
            return;
        }
        if ($backupDir === '') {
            throw new XneException('the files put back to HEAD need a backup');
        }
        $head = $this->treeBlobs('HEAD');
        $this->gitPaths(['reset', '-q', 'HEAD'], $paths, 'reset (index back to HEAD)');
        $inHead = [];
        foreach ($paths as $p) {
            if (isset($head[$p])) {
                $inHead[] = $p;
            } elseif (is_link($this->root . '/' . $p) || file_exists($this->root . '/' . $p)) {
                Guard::guardedMoveAside($this->root, $p, $backupDir . '/git-dirty');
            }
        }
        $this->gitPaths(['checkout', 'HEAD'], $inHead, 'checkout (files back to HEAD)');
    }

    /**
     * The move to $sha: a fast-forward, or with $merge a merge commit that keeps the checkout's own commits (the
     * kernel's migration run records). $keep: the site's own files (kept around the move, skip-worktree after it);
     * $untrackedAside: untracked files the target adds, moved into the backup; $normalize: tracked files put back to
     * HEAD first (normalize()). A failed merge is aborted. @param list<string> $keep @param list<string> $untrackedAside
     * @param list<string> $normalize
     */
    public function move(string $sha, array $keep, array $untrackedAside, array $normalize, string $backupDir, bool $merge, string $identity = ''): void
    {
        if (($untrackedAside !== [] || $normalize !== []) && $backupDir === '') {
            throw new XneException('the untracked files git would write need a backup to wait in');
        }
        $this->aroundOwn($keep, $backupDir, function () use ($sha, $untrackedAside, $normalize, $backupDir, $merge, $identity): void {
            foreach ($untrackedAside as $p) {
                Guard::guardedMoveAside($this->root, $p, $backupDir . '/git-untracked');
            }
            $this->normalize($normalize, $backupDir);
            if (!$merge) {
                // mode changes are left out here as in the sorting (dirtyPaths): a chmod by the host is not a local edit
                $r = $this->git(['-c', 'core.fileMode=false', 'merge', '--ff-only', '--quiet', $sha], 1800);
                if ($r['exit'] !== 0) {
                    throw new XneException('git merge --ff-only failed: ' . trim($r['err']));
                }
                return;
            }
            $name = 'xne';
            $mail = 'xne@localhost';
            if (preg_match('/^\s*(.*?)\s*<([^>]+)>\s*$/', $identity, $m)) {
                $name = $m[1] !== '' ? $m[1] : $name;
                $mail = $m[2];
            }
            $r = $this->git(['-c', 'core.fileMode=false', '-c', 'user.name=' . $name, '-c', 'user.email=' . $mail, 'merge', '--no-ff', '--no-edit', '--quiet',
                '-m', 'Merge ' . substr($sha, 0, 12) . ' into the installation (xne upgrade)', $sha], 1800);
            if ($r['exit'] !== 0) {
                $this->git(['merge', '--abort']);
                throw new XneException('git merge failed (aborted): ' . trim($r['err'] . ' ' . $r['out']));
            }
        });
        if ($merge ? !$this->isAncestor($sha, 'HEAD') : $this->head() !== $sha) {
            throw new XneException('HEAD does not contain the target after the move');
        }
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
     * The tracked files without the skip-worktree flag whose folder is a link out of the install (migrations linked to
     * the site's arc/ folder, a hosted install, 2026-12-04). git cannot reach them ("is beyond a symbolic link"),
     * so it takes them for deleted, and a merge refuses to stash them. @return list<string>
     */
    public function beyondLinks(): array
    {
        $out = [];
        $dirs = [];
        foreach (explode("\n", $this->git(['ls-files', '-v'])['out']) as $l) {
            if (strncmp($l, 'H ', 2) !== 0 || strpos($l, '/') === false) {
                continue;
            }
            $p = substr($l, 2);
            $d = dirname($p);
            if (!isset($dirs[$d])) {
                $dirs[$d] = !Fs::inside($this->root, $this->root . '/' . $d);
            }
            if ($dirs[$d]) {
                $out[] = $p;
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
        $this->move($sha, $keep, $same, [], $backupDir, false);
    }

    /** git reset --keep to $sha, the site's own files ($keep) kept as fastForward() keeps them. @param list<string> $keep */
    public function resetKeep(string $sha, array $keep = [], string $backupDir = ''): void
    {
        $this->aroundOwn($keep, $backupDir, function () use ($sha): void {
            // stat data of root's or another process's writes would make git take a clean file for a changed one
            $this->git(['update-index', '-q', '--refresh'], 1800);
            $r = $this->git(['-c', 'core.fileMode=false', 'reset', '--keep', '--quiet', $sha], 1800);
            if ($r['exit'] !== 0) {
                throw new XneException('git reset --keep failed: ' . trim($r['err']));
            }
        });
    }

    /**
     * Runs $move with the site's own files $keep out of git's way, and puts them back (flag included) after it.
     * A file whose folder leads out of the install (migrations/runs linked to the site's arc/state) is left where it
     * is, and its flag is set (again: a move by an older xne may have lifted it; a tracked file behind a folder link that
     * never had it gets it, see beyondLinks()): git does not write behind a folder
     * link, and xne never moves a file there. Every move happens inside the try, so a refused or failed move still
     * brings back the files moved before it.
     */
    private function aroundOwn(array $keep, string $backupDir, callable $move): void
    {
        $outside = [];
        foreach ($keep as $i => $p) {
            if (!Fs::inside($this->root, dirname($this->root . '/' . $p))) {
                $outside[] = $p;
                unset($keep[$i]);
            }
        }
        $keep = array_values($keep);
        // tracked files behind a folder link that were never flagged: git cannot reach them either
        $outside = array_values(array_unique(array_merge($outside, $this->beyondLinks())));
        if ($outside !== []) {
            $this->gitPaths(['update-index', '--skip-worktree'], $outside, 'update-index (files behind a folder link)');
        }
        if ($keep === []) {
            $move();
            return;
        }
        if ($backupDir === '') {
            throw new XneException("the site's own files need a backup to wait in during the git move");
        }
        $this->git(array_merge(['update-index', '--no-skip-worktree', '--'], $keep));
        try {
            foreach ($keep as $p) {
                Guard::guardedMoveAside($this->root, $p, $backupDir . '/git-own');
            }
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

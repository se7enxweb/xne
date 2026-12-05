<?php
declare(strict_types=1);

namespace Xne\Client;

use Xne\Config;
use Xne\Db\Factory;
use Xne\Fs;
use Xne\Method\FilePatch;
use Xne\Method\Git;
use Xne\XneException;

/**
 * Apply: the upgrade itself, in this order, with an automatic rollback (F3) when any step after the backup fails:
 * lock, plan check, verified backup, maintenance (F4: keep serving by default, or the kernel's 503 page), files
 * (file patch or git fast-forward), the kernel's exp:upgrade (libraries, database, scripts) or the SQL update files,
 * the extension autoloads and targeted cache clears, the health check, maintenance off, backup rotation.
 */
final class Apply
{
    /**
     * Folders a kernel upgrade step may write although a file patch never does (exp:upgrade writes
     * settings/override/*.ini.append.php for new features): archived whole with their listing, so a rollback restores
     * them and moves aside what the upgrade added. The kernel's own caption keeps settings/override for the same reason.
     */
    public const SETTINGS_DIRS = ['settings/override', 'settings/siteaccess'];

    /** @var Config */
    private $cfg;
    /** @var string */
    private $root;
    /** @var callable|null */
    private $progress;
    /** @var string|null for tests: fail on purpose after this step (env XNE_TEST_FAIL_AFTER) */
    private $failAfter;

    public function __construct(Config $cfg, string $root, ?callable $progress = null)
    {
        $this->cfg = $cfg;
        $this->root = $root;
        $this->progress = $progress;
        $f = getenv('XNE_TEST_FAIL_AFTER');
        $this->failAfter = $f === false || $f === '' ? null : $f;
    }

    private function say(string $m): void
    {
        if ($this->progress) {
            ($this->progress)($m);
        }
    }

    private function checkpoint(string $step): void
    {
        if ($this->failAfter === $step) {
            throw new XneException("forced failure after the step \"$step\" (XNE_TEST_FAIL_AFTER)");
        }
    }

    /** @return resource the lock, held until the process ends */
    public static function lock(Config $cfg, string $root)
    {
        $dir = Fs::join($cfg->get('state_dir'), 'installs', Backup::installId($root));
        Fs::mkdir($dir, 0700);
        $h = fopen($dir . '/lock', 'c');
        if ($h === false || !flock($h, LOCK_EX | LOCK_NB)) {
            throw XneException::refused('another xne run holds the lock of this install');
        }
        return $h;
    }

    /**
     * @param array<string,string> $opt the plan options
     * @return array<string,mixed> the result (ok, steps, backup, rollback ...)
     */
    public function run(Plan $plan, array $opt): array
    {
        $d = $plan->data;
        $res = ['ok' => false, 'from' => $d['install']['version'], 'steps' => []];
        if ($d['up_to_date']) {
            $res['ok'] = true;
            $res['up_to_date'] = true;
            return $res;
        }
        $res['to'] = $d['target']['version'];
        $res['target'] = $d['target'];
        if ($d['blocked']) {
            throw XneException::refused("the upgrade is refused:\n  - " . implode("\n  - ", $d['blocked']));
        }
        $lock = self::lock($this->cfg, $this->root);
        $det = $plan->detect;
        $owner = $det['owner'];
        $k = new Kernel($this->root, $this->cfg, $owner);
        $method = (string) $d['method'];
        $diff = $d['diff'] ?? null;
        $target = $plan->target->files();
        $tree = $plan->target->tree();
        $sha = (string) $d['target']['sha'];
        $git = $method === 'git' ? new Git($this->root) : null;
        $keepOwn = [];
        $untrackedSame = [];
        $ga = null;
        $normalize = [];
        $absent = [];
        $normalizeArchived = [];

        if ($git !== null) {
            $this->say('git: fetching ' . substr($sha, 0, 12));
            $url = $plan->source !== null && $plan->source->name() === 'github' ? 'https://github.com/' . $this->cfg->get('github_repo') . '.git' : '';
            $git->fetch($sha, (string) $d['target']['ref'], $url);
            $this->say('git: sorting the checkout\'s own commits and changed files');
            $ga = $git->analyse($sha, Git::options($this->cfg));
            if ($ga['problems'] !== []) {
                throw XneException::refused("git:\n  - " . implode("\n  - ", array_slice($ga['problems'], 0, 12)));
            }
            if ($git->isAncestor($sha, 'HEAD') && $ga['normalize'] === [] && $ga['untracked_aside'] === []) {
                // the target is in the checkout already (fetched only now): nothing to do, no backup
                flock($lock, LOCK_UN);
                $res['ok'] = true;
                $res['up_to_date'] = true;
                $res['steps'][] = 'the checkout already contains ' . substr($sha, 0, 12);
                return $res;
            }
            $diff['update'] = $git->changed($sha);
            // the site's own files (skip-worktree, and the edits Keep[] names) the move changes stay the site's;
            // untracked files the target adds wait in the backup when they are the target's or an upstream copy
            $keepOwn = array_values(array_unique(array_merge($git->keptOwn($sha), $ga['keep'])));
            $untrackedSame = $ga['untracked_aside'];
            // every file the site keeps as its own (skip-worktree, Keep[], an edit the move leaves alone) is no
            // difference for the health check, not only the ones this move changes: a site's own file the release
            // leaves alone (a robots.txt, a trimmed design folder, an .autoloadignore of its own) differs from
            // share/filelist.md5 before and after the move alike
            $diff['own'] = array_values(array_unique(array_merge($git->skipWorktree(), $ga['keep'], $ga['left'])));
            $normalize = $ga['normalize'];
            $absent = array_values(array_intersect($ga['absent'], $normalize));
            $normalizeArchived = array_values(array_diff($normalize, $absent));
        }

        // backup
        // a git install keeps its old files in git itself (the rollback is git reset --keep); a file patch archives
        // them. The site's own files of a git install and the untracked files git will write are archived too.
        // So are the tracked files a git install has changed (upstream copies and edits the move puts back to HEAD).
        $changed = $git !== null ? array_merge($keepOwn, $untrackedSame, $normalizeArchived) : array_merge($diff['update'] ?? [], $diff['local_edits'] ?? [], $diff['remove'] ?? []);
        if ($ga !== null) {
            // a git install's own edits the move replaces (git_local_edits=aside): a plain copy in kept/ as for a file patch
            $diff['local_edits'] = $ga['aside'];
        }
        if ($method === 'filepatch' && ($opt['shared'] ?? '') === 'write') {
            $changed = array_merge($changed, $diff['shared']);
        }
        $drv = null;
        if (($d['database']['mode'] ?? 'none') !== 'none') {
            $drv = Factory::driver(Factory::settings($this->root)[0]);
        }
        $bk = new Backup($this->cfg, $this->root);
        $info = [
            'from_version' => $d['install']['version'], 'target' => $d['target'], 'method' => $method,
            // normalize: tracked files that differed from HEAD (put back by the rollback from this backup); absent: those
            // of them that were missing (the rollback moves aside what git put there)
            'git' => $git !== null ? ['head' => $git->head(), 'branch' => $det['git']['branch'] ?? '', 'keep_own' => $keepOwn, 'untracked_same' => $untrackedSame,
                'normalize' => $normalizeArchived, 'absent' => $absent, 'merge' => (bool) ($ga['merge'] ?? false)] : null,
            'maintenance' => $this->cfg->get('maintenance'),
            // the rollback restores files as this user (xne runs as root; a restored file owned by root would make
            // the next detection take root for the install's owner, and the kernel's tools would run as root)
            'owner' => $owner,
        ];
        if ($method === 'filepatch' && ($opt['shared'] ?? '') === 'write' && !empty($diff['shared'])) {
            // the rollback restores these through the same links (and only these)
            $info['shared_write'] = true;
            $info['shared_files'] = array_values($diff['shared']);
        }
        $b = $bk->create($changed, $diff['local_edits'] ?? [], array_merge($d['libraries']['needed'] ? $d['libraries']['dirs'] : [], self::SETTINGS_DIRS), $drv, $info, $this->progress);
        $res['backup'] = ['id' => $b['id'], 'dir' => $b['dir'], 'files' => $b['files']['count'], 'db' => $b['db'] === null ? null : ['engine' => $b['db']['engine'], 'tables' => count($b['db']['tables']), 'bytes' => $b['db']['bytes']]];
        $res['steps'][] = 'backup verified';
        $this->checkpoint('backup');

        $maintOn = false;
        // the vcc sites Serve::hold() sent to Apache before the files changed (restart() returns them)
        $held = [];
        // whether a step that writes the database has started: a rollback before it leaves the database alone (its
        // restore takes locks a live site waits on, and can only give back what is already there)
        $dbTouched = false;
        $applied = ['added' => [], 'written' => 0, 'removed' => 0];
        try {
            if ($this->cfg->get('maintenance') === 'page') {
                $maintOn = $k->maintenance('on', $this->cfg->get('maintenance_until'));
                $res['steps'][] = $maintOn ? 'maintenance on' : 'maintenance page not available before the files land';
            }
            if ($this->cfg->get('restart') === 'auto' && $this->cfg->get('restart_hold') === 'fallback') {
                // persistent Velocity workers must not mix the old and the new tree: Apache serves meanwhile. Off by
                // default: returning a site with "vcc enable" converges every vcc site of the node through Plesk
                // (web, 2026-12-04: over 45 minutes under vcc's node lock, blocking every other vcc action)
                $hold = Serve::hold($this->cfg, $this->root, $this->progress);
                $held = $hold['held'];
                $b = $bk->setState($b, 'applying', ['held' => $held]);
                foreach ($hold['steps'] as $x) {
                    $res['steps'][] = 'hold: ' . $x;
                }
            }

            // files
            if ($git !== null) {
                $merge = (bool) $ga['merge'];
                $this->say('git: ' . ($merge ? 'merge of ' : 'fast-forward to ') . substr($sha, 0, 12) . ($normalize !== [] ? ', ' . count($normalize) . ' changed file(s) put back to HEAD first' : ''));
                try {
                    $git->move($sha, $keepOwn, $untrackedSame, $normalize, (string) $b['dir'], $merge, $this->cfg->get('git_identity'));
                } finally {
                    // root's git leaves .git/index and the files it wrote owned by root: give them to the owner
                    $git->giveBack((int) $owner['uid'], (int) $owner['gid'], array_merge($diff['update'], $keepOwn, $normalize));
                }
                $res['steps'][] = ($merge ? 'git merge ' . substr($sha, 0, 12) . ' into ' . substr((string) $b['git']['head'], 0, 12) . ' (the checkout\'s own commits kept: '
                    . count($ga['own_commit_paths']) . ' file(s) under ' . implode(', ', $this->cfg->list('git_own_paths')) . ')'
                    : 'git fast-forward ' . substr((string) $b['git']['head'], 0, 12) . '..' . substr($sha, 0, 12));
                if ($normalize !== []) {
                    $res['steps'][] = count($ga['dirty']['target']) . ' changed file(s) already the target\'s and ' . count($ga['dirty']['upstream'])
                        . ' copies of other upstream versions put back and moved with git (copies in the backup)' . ($ga['aside'] !== [] ? '; ' . count($ga['aside']) . ' own edit(s) kept aside' : '');
                }
                if ($ga['left'] !== []) {
                    $res['steps'][] = "the site's own edits the target leaves alone stay as they are: " . implode(', ', array_slice($ga['left'], 0, 20)) . (count($ga['left']) > 20 ? ', ...' : '');
                }
                if ($keepOwn !== []) {
                    $res['steps'][] = "the site's own files kept (skip-worktree): " . implode(', ', array_slice($keepOwn, 0, 20)) . (count($keepOwn) > 20 ? ', ...' : '');
                }
                if ($untrackedSame !== []) {
                    $res['steps'][] = count($untrackedSame) . ' untracked file(s) the target adds (its own content or an upstream copy) moved into the backup, now tracked';
                }
            } else {
                $this->say('files: writing ' . (count($diff['add']) + count($diff['update']) + count($diff['local_edits'])) . ', retiring ' . count($diff['remove']));
                $applied['added'] = $diff['add'];
                $b = $bk->setState($b, 'applying', ['applied' => $applied]);
                $r = FilePatch::apply($this->root, $tree, $diff, $target, $b['dir'] . '/aside', $owner, ($opt['shared'] ?? '') === 'write');
                $applied['written'] = $r['written'];
                $applied['removed'] = $r['removed'];
                $res['steps'][] = "files: {$r['written']} written, {$r['removed']} retired, " . count($diff['local_edits']) . ' local edit(s) kept aside';
            }
            if ($this->cfg->get('owner_fix') !== 'none') {
                // root-owned files of the install (a git or cache command run as root earlier) back to the owner
                $of = Owner::fix($this->root, (int) $owner['uid'], (int) $owner['gid']);
                if ($of['fixed'] > 0) {
                    $res['steps'][] = $of['fixed'] . ' root-owned entr' . ($of['fixed'] === 1 ? 'y' : 'ies') . ' given back to ' . $owner['user'] . ' (e.g. ' . implode(', ', array_slice($of['examples'], 0, 5)) . ')';
                }
            }
            $b = $bk->setState($b, 'applying', ['applied' => $applied]);
            $this->checkpoint('files');
            if ($this->cfg->get('maintenance') === 'page' && !$maintOn) {
                $maintOn = $k->maintenance('on', $this->cfg->get('maintenance_until'));
                if ($maintOn) {
                    $res['steps'][] = 'maintenance on';
                }
            }

            // composer.json follows the release (merged: the site's extension packages kept), through a link
            // into a capture's arc/ tree when it is one; its old content is in the backup (a library file)
            if (!empty($d['composer']['write'])) {
                $cj = $this->root . '/composer.json';
                $real = is_link($cj) ? (string) realpath($cj) : $cj;
                if ($real === '' || !is_file($real)) {
                    throw new XneException('composer.json is a link to nothing: it cannot follow the release');
                }
                Fs::atomicWrite($real, \Xne\Method\ComposerMerge::encode((array) $d['composer']['json']), fileperms($real) & 0777);
                if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                    @chown($real, $owner['uid']);
                    @chgrp($real, $owner['gid']);
                }
                $res['steps'][] = 'composer.json follows the release: ' . count((array) $d['composer']['added']) . ' new package(s), '
                    . count((array) $d['composer']['kept']) . ' site package(s) kept';
            }

            // libraries + database + scripts (from here on the database may change)
            $dbTouched = true;
            $mode = $d['database']['mode'];
            $ran = [];
            if ($mode === 'kernel') {
                $stages = $d['database']['stages'];
                if (!in_array('libraries', $stages, true) && $this->cfg->get('libraries') !== 'skip') {
                    // the new kernel may report its libraries stage pending although the plan did not: run it in
                    // order only when its folders are in the backup, else stop here and roll back (never run unbacked)
                    $pend = $k->pendingStages(['libraries']);
                    if ($pend !== null && ($pend['libraries'] ?? 0) > 0) {
                        if (!$d['libraries']['needed']) {
                            throw new XneException('the kernel reports ' . $pend['libraries'] . ' pending libraries step(s) after the files landed, and the library folders are not in the backup: run xne upgrade again (the plan then backs them up)');
                        }
                        $stages = array_merge(['libraries'], $stages);
                    }
                }
                // a file patch put the code in place itself: tell the kernel, whose code step would otherwise stay
                // pending on a git checkout (its commits are left as they were) and block the later stages
                $code = ['args' => [], 'note' => ''];
                if ($git === null) {
                    $supported = Kernel::supportsCodeApplied($this->root);
                    $code = Kernel::codeStageArgs($supported, $stages, $sha, $supported ? null : $k->pendingSteps(Kernel::earlierStages($stages)));
                    if ($code['note'] !== '') {
                        $this->say($code['note']);
                        $res['steps'][] = $code['note'];
                    }
                }
                // the libraries stage skipped on purpose: the kernel (now the target's) records it with the reason
                $skip = Kernel::skipStageArgs(Kernel::supportsSkipStage($this->root), $stages, $this->cfg->get('libraries') === 'skip', $this->cfg->get('skip_reason'));
                if ($skip !== []) {
                    $note = 'libraries stage skipped on purpose: ' . trim($this->cfg->get('skip_reason'));
                    $this->say($note);
                    $res['steps'][] = $note;
                }
                $this->say('kernel: exp:upgrade ' . implode(',', $stages));
                $rep = $k->upgrade($stages, $git !== null ? $sha : '', in_array('libraries', $stages, true) ? (array) ($d['libraries']['update'] ?? []) : [], array_merge($code['args'], $skip));
                $ran = $stages;
                $res['kernel_upgrade'] = $rep['summary'] ?? null;
                $res['steps'][] = 'kernel exp:upgrade ' . implode(',', $ran) . ': ' . json_encode($rep['summary'] ?? 'done');
            } elseif ($mode === 'sql') {
                foreach ($d['database']['sql_files'] as $f) {
                    $this->say("database: $f");
                    $n = $drv->runSqlFile($tree . '/' . $f);
                    $res['steps'][] = "database: $f ($n statements)";
                }
                if (!$d['database']['sql_files']) {
                    $res['steps'][] = 'database: no SQL update file for this step';
                }
            }
            $this->checkpoint('database');

            // finish
            $this->say('finish: autoloads and caches');
            $k->autoloads();
            $tags = $k->clearCaches($this->cfg->list('cache_tags'));
            $res['steps'][] = 'extension autoloads; caches cleared: ' . implode(', ', $tags);
            if ($this->cfg->get('finish') === 'velocity') {
                $k->velocityDeploy();
                $res['steps'][] = 'exp:velocity deploy';
            }
            if ($this->cfg->get('restart') === 'auto') {
                foreach (Serve::restart($this->cfg, $this->root, $this->progress, $held) as $x) {
                    $res['steps'][] = 'restart: ' . $x;
                }
            }
            foreach ($this->cfg->list('after_console') as $cmd) {
                $this->say("after: bin/php/console $cmd");
                $r = $k->run('bin/php/console', preg_split('/\s+/', trim($cmd)) ?: [], false);
                if ($r['exit'] !== 0) {
                    throw new XneException("after: bin/php/console $cmd failed (exit {$r['exit']}): " . trim(substr($r['err'] . ' ' . $r['out'], -400)));
                }
                $res['steps'][] = "after: bin/php/console $cmd";
            }
            $this->checkpoint('finish');

            // health
            $this->say('health check');
            $res['health'] = Health::run($this->cfg, $this->root, $k, $diff, $target, $ran, $method);
            $res['steps'][] = 'health check passed';
            $this->checkpoint('health');
            if ($maintOn) {
                $k->maintenance('off');
                $res['steps'][] = 'maintenance off';
            }
        } catch (\Throwable $e) {
            $res['error'] = $e->getMessage();
            $this->say('FAILED: ' . $e->getMessage() . ' -- rolling back');
            try {
                if ($maintOn) {
                    try {
                        $k->maintenance('off');
                    } catch (\Throwable $x) {
                    }
                }
                $b = $bk->setState($b, 'rolling-back', ['applied' => $applied, 'error' => $e->getMessage()]);
                $rb = (new Rollback($this->cfg, $this->root, $this->progress))->run($b, $dbTouched);
                if (!$dbTouched) {
                    $res['steps'][] = 'the database was not restored: no step that writes it had started';
                }
                $bk->setState($b, 'rolled-back', ['rollback' => $rb]);
                $res['rolled_back'] = true;
                $res['rollback'] = $rb;
                $res['steps'][] = 'automatic rollback done: ' . $rb['restored'] . ' file(s) restored, ' . count($rb['moved_aside']) . ' moved aside' . ($rb['database'] ? ', database restored (' . ($rb['database_method'] ?? 'in-place') . ')' : '');
            } catch (\Throwable $rbe) {
                $res['rolled_back'] = false;
                $res['rollback_error'] = $rbe->getMessage();
                $bk->setState($b, 'rollback-failed', ['rollback_error' => $rbe->getMessage()]);
            }
            flock($lock, LOCK_UN);
            return $res;
        }
        $b = $bk->setState($b, 'applied', ['applied' => $applied, 'to_version' => $d['target']['version']]);
        $res['rotated'] = $bk->rotate($this->cfg->int('backup_keep'), (string) $b['id']);
        $res['ok'] = true;
        $res['kept_aside'] = $diff['local_edits'] ?? [];
        flock($lock, LOCK_UN);
        return $res;
    }
}

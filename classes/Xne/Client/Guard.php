<?php
declare(strict_types=1);

namespace Xne\Client;

use Xne\Fs;
use Xne\XneException;

/**
 * The only code in xne that removes or moves away files (tests/php/GuardTest.php fails on any unlink, rmdir or
 * rename-away anywhere else). Nothing of an install is ever deleted: a file an upgrade retires, or a file a rollback
 * takes back, is moved into the backup's "aside" folder, where it stays until the backup itself is rotated away.
 * Rotation removes only whole backup folders inside the xne state folder that carry xne's marker file.
 */
final class Guard
{
    public const MARKER = '.xne-backup';

    /** Removes one of xne's own temporary files ("<name>.xne-tmp-<pid>-<hex>"), nothing else. */
    public static function guardedRemoveTemp(string $path): void
    {
        if (!preg_match('/\.xne-tmp-\d+-[0-9a-f]{6}$/', $path)) {
            throw new XneException("refused to remove $path: not an xne temporary file");
        }
        if (is_file($path) || is_link($path)) {
            @unlink($path);
        }
    }

    /**
     * Moves the install file $root/$rel to $asideRoot/$rel (inside a backup). The path must be safe and stay inside
     * the install (a symlinked folder that leads out of it is refused), and the aside folder must be a backup.
     */
    public static function guardedMoveAside(string $root, string $rel, string $asideRoot): void
    {
        if (!Fs::safeRel($rel)) {
            throw new XneException("refused to move $rel: unsafe path");
        }
        if (!is_file(dirname($asideRoot) . '/' . self::MARKER) && !is_file($asideRoot . '/' . self::MARKER)) {
            throw new XneException("refused to move $rel: $asideRoot is not inside an xne backup");
        }
        $src = $root . '/' . $rel;
        if (!is_file($src) && !is_link($src)) {
            return;
        }
        if (!Fs::inside($root, dirname($src))) {
            throw new XneException("refused to move $rel: its folder leads out of the install");
        }
        $dst = $asideRoot . '/' . $rel;
        Fs::mkdir(dirname($dst), 0700);
        if (file_exists($dst) || is_link($dst)) {
            $dst .= '.' . date('His') . '-' . bin2hex(random_bytes(2));
        }
        if (!self::guardedMoveEntry($src, $dst)) {
            throw new XneException("cannot move $rel aside into the backup");
        }
    }

    /**
     * Moves the file or link $src to $dst, also from one file system to another: a link stays a link (pointing where
     * it pointed; PHP's rename() across file systems would copy what it leads to and drop the link), a file is copied
     * with its mode and owner and then unlinked. false when it cannot be done ($src is then untouched).
     */
    private static function guardedMoveEntry(string $src, string $dst): bool
    {
        if (is_link($src)) {
            // on the same file system a rename moves the link itself (a Windows junction too, which symlink() could
            // not make again without the right); only across file systems is the link made anew where it pointed
            $l = @lstat($src);
            $d = @stat(dirname($dst));
            if (is_array($l) && is_array($d) && $l['dev'] === $d['dev'] && @rename($src, $dst)) {
                return true;
            }
            $target = readlink($src);
            if ($target === false || !Fs::symlink($target, $dst)) {
                return false;
            }
            $st = @lstat($src);
            // the owner is kept where the platform has owners (no lchown() on Windows)
            if (is_array($st) && function_exists('lchown')) {
                @lchown($dst, $st['uid']);
                @lchgrp($dst, $st['gid']);
            }
            return @unlink($src);
        }
        $a = @stat($src);
        $b = @stat(dirname($dst));
        // the same file system: a rename (and when it fails, as Windows does on a file in use, the copy below)
        if (is_array($a) && is_array($b) && $a['dev'] === $b['dev'] && @rename($src, $dst)) {
            return true;
        }
        if (!is_array($a) || !@copy($src, $dst)) {
            return false;
        }
        @chmod($dst, $a['mode'] & 07777);
        if (function_exists('posix_geteuid')) {
            @chown($dst, $a['uid']);
            @chgrp($dst, $a['gid']);
        }
        return @unlink($src);
    }

    /**
     * Moves $asideRoot/$rel (a file or link guardedMoveAside() put into a backup) back to $root/$rel. Whatever is at
     * $root/$rel now is first moved aside into $replacedRoot (inside the backup too): nothing is removed.
     */
    public static function guardedMoveBack(string $asideRoot, string $rel, string $root, string $replacedRoot): void
    {
        if (!Fs::safeRel($rel)) {
            throw new XneException("refused to move $rel back: unsafe path");
        }
        if (!is_file(dirname($asideRoot) . '/' . self::MARKER) && !is_file($asideRoot . '/' . self::MARKER)) {
            throw new XneException("refused to move $rel back: $asideRoot is not inside an xne backup");
        }
        $src = $asideRoot . '/' . $rel;
        if (!is_file($src) && !is_link($src)) {
            return;
        }
        $dst = $root . '/' . $rel;
        if (!Fs::inside($root, dirname($dst))) {
            throw new XneException("refused to move $rel back: its folder leads out of the install");
        }
        self::guardedMoveAside($root, $rel, $replacedRoot);
        Fs::mkdir(dirname($dst));
        if (!self::guardedMoveEntry($src, $dst)) {
            throw new XneException("cannot move $rel back from the backup");
        }
    }

    /**
     * Removes the install folder $root/$rel and the folders below it once they are empty (their files moved aside
     * into a backup); a folder that still holds anything, a link and a path that leads out of the install are left.
     */
    public static function guardedRemoveEmptyDirs(string $root, string $rel): void
    {
        if (!Fs::safeRel($rel)) {
            throw new XneException("refused to remove $rel: unsafe path");
        }
        $dir = $root . '/' . $rel;
        if (is_link($dir) || !is_dir($dir) || !Fs::inside($root, $dir)) {
            return;
        }
        foreach ((array) scandir($dir) as $e) {
            if ($e !== '.' && $e !== '..' && !is_link($dir . '/' . $e) && is_dir($dir . '/' . $e)) {
                self::guardedRemoveEmptyDirs($root, $rel . '/' . $e);
            }
        }
        @rmdir($dir);
    }

    /**
     * Removes a whole backup folder during rotation: it must be inside $stateRoot (symlinks resolved) and carry the
     * marker file. Nothing outside the xne state folder can match.
     */
    public static function guardedRemoveBackup(string $stateRoot, string $dir): void
    {
        $real = realpath($dir);
        $state = realpath($stateRoot);
        if ($real === false || $state === false || $real === $state || !\Xne\Fs::under($state, $real)) {
            throw new XneException("refused to remove $dir: not inside the xne state folder");
        }
        if (!is_file($real . '/' . self::MARKER)) {
            throw new XneException("refused to remove $dir: no xne backup marker");
        }
        self::removeTree($real);
    }

    /** Removes a release cache folder (inside $cacheRoot, marked with .xne-release), e.g. a damaged extraction. */
    public static function guardedRemoveCache(string $cacheRoot, string $dir): void
    {
        $real = realpath($dir);
        $cache = realpath($cacheRoot);
        if ($real === false || $cache === false || $real === $cache || !\Xne\Fs::under($cache, $real) || !is_file($real . '/.xne-release')) {
            throw new XneException("refused to remove $dir: not a marked xne release cache");
        }
        self::removeTree($real);
    }

    /** The marker of a stage folder (a new tree xne builds next to an install before a migration swaps it in). */
    public const STAGE_MARKER = '.xne-stage';

    /**
     * The swap of a migration: the install folder $root becomes $old (".xne-old-<id>" next to it, kept whole: it is the
     * files backup), and the stage folder (marked, next to it) becomes $root. Both renames stay on one file system,
     * so each is atomic; when the second fails, the first is undone at once.
     */
    public static function guardedSwapIn(string $root, string $stage, string $old): void
    {
        self::checkSibling($root, $stage, '.xne-stage-');
        self::checkSibling($root, $old, '.xne-old-');
        if (!is_file($stage . '/' . self::STAGE_MARKER)) {
            throw new XneException("refused to swap in $stage: no xne stage marker");
        }
        if (file_exists($old) || is_link($old)) {
            throw new XneException("refused to swap: $old exists");
        }
        if (is_link($root)) {
            throw new XneException("refused to swap: $root is a link; migrate the folder it leads to");
        }
        if (!@rename($root, $old)) {
            throw new XneException("cannot move $root aside to $old");
        }
        if (!@rename($stage, $root)) {
            @rename($old, $root);
            throw new XneException("cannot move the new tree $stage to $root (the install is back in place)");
        }
    }

    /**
     * The rollback of a swap: the migrated tree at $root goes to $failed (".xne-failed-<id>", kept for a look), the old
     * tree $old comes back to $root.
     */
    public static function guardedSwapBack(string $root, string $old, string $failed): void
    {
        self::checkSibling($root, $old, '.xne-old-');
        self::checkSibling($root, $failed, '.xne-failed-');
        if (!is_dir($old) || is_link($old)) {
            throw new XneException("refused to swap back: the old tree $old is not there");
        }
        if (file_exists($failed) || is_link($failed)) {
            throw new XneException("refused to swap back: $failed exists");
        }
        if (file_exists($root) && !@rename($root, $failed)) {
            throw new XneException("cannot move the migrated tree $root aside to $failed");
        }
        if (!@rename($old, $root)) {
            throw new XneException("cannot move the old tree $old back to $root");
        }
    }

    /** A stage that was never swapped in (a failure before the swap) is kept as ".xne-failed-<id>" next to it. */
    public static function guardedParkStage(string $stage, string $failed): void
    {
        if (!is_file($stage . '/' . self::STAGE_MARKER) || strpos(basename($stage), '.xne-stage-') === false) {
            throw new XneException("refused to park $stage: not an xne stage");
        }
        if (dirname($stage) !== dirname($failed) || strpos(basename($failed), '.xne-failed-') === false || file_exists($failed)) {
            throw new XneException("refused to park $stage as $failed");
        }
        if (!@rename($stage, $failed)) {
            throw new XneException("cannot park the stage $stage as $failed");
        }
    }

    /**
     * A new install's folder (a hybrid's --into) from its stage: $stage (marked) becomes $into, which must not exist.
     */
    public static function guardedPlaceStage(string $stage, string $into): void
    {
        if (!is_file($stage . '/' . self::STAGE_MARKER) || strpos(basename($stage), '.xne-stage-') === false || dirname($stage) !== dirname($into)) {
            throw new XneException("refused to place $stage as $into");
        }
        if (file_exists($into) || is_link($into)) {
            throw new XneException("refused to place the new install: $into exists");
        }
        if (!@rename($stage, $into)) {
            throw new XneException("cannot move the new tree $stage to $into");
        }
    }

    /** The placed install $into (a hybrid's) goes to $failed on rollback. */
    public static function guardedUnplace(string $into, string $failed): void
    {
        self::checkSibling($into, $failed, '.xne-failed-');
        if (!is_file($into . '/' . self::STAGE_MARKER)) {
            throw new XneException("refused to move $into: it was not made by xne");
        }
        if (file_exists($failed) || !@rename($into, $failed)) {
            throw new XneException("cannot move $into aside to $failed");
        }
    }

    private static function checkSibling(string $root, string $other, string $prefix): void
    {
        if (dirname($root) !== dirname($other) || strpos(basename($other), basename($root) . $prefix) !== 0) {
            throw new XneException("refused: $other is not an xne folder ($prefix) next to $root");
        }
    }

    private static function removeTree(string $dir): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if ($f->isDir() && !$f->isLink()) {
                @rmdir($f->getPathname());
            } else {
                @unlink($f->getPathname());
            }
        }
        @rmdir($dir);
    }
}

<?php
declare(strict_types=1);

namespace Xne\Client;

/**
 * owner_fix=auto: the files of an install belong to its owner (the site's system user). A git command, a cache clear
 * or a copy run as root leaves files owned by root in the tree; the site's PHP then cannot rewrite them, and the next
 * git pull or upgrade run as the owner fails ("Permission denied", "unable to unlink"). xne gives every root-owned
 * entry of the install back to the owner, links themselves (never what they point to), without following a link into
 * another folder. var/ is left out: it is the site's data, large, and often a link into a capture's arc/ tree.
 */
final class Owner
{
    /** @param list<string> $skip top-level entries left out @return array{fixed: int, examples: list<string>} */
    public static function fix(string $root, int $uid, int $gid, array $skip = ['var'], bool $dryRun = false): array
    {
        $res = ['fixed' => 0, 'examples' => []];
        if ($uid === 0 || !function_exists('posix_geteuid') || (!$dryRun && posix_geteuid() !== 0)) {
            return $res;
        }
        $skip = array_flip($skip);
        $one = static function (string $path, string $rel) use (&$res, $uid, $gid, $dryRun): void {
            $st = @lstat($path);
            if (!is_array($st) || $st['uid'] !== 0) {
                return;
            }
            if (!$dryRun) {
                @lchown($path, $uid);
                @lchgrp($path, $gid);
            }
            $res['fixed']++;
            if (count($res['examples']) < 10) {
                $res['examples'][] = $rel;
            }
        };
        $one($root, '.');
        foreach (scandir($root) ?: [] as $top) {
            if ($top === '.' || $top === '..' || isset($skip[$top])) {
                continue;
            }
            $p = $root . '/' . $top;
            $one($p, $top);
            if (is_link($p) || !is_dir($p)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($p, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST,
                \RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($it as $f) {
                $one((string) $f, substr((string) $f, strlen($root) + 1));
            }
        }
        return $res;
    }
}

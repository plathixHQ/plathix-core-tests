<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/** Traverses the file tree: the sole traversal owner for scanners. Hidden directories and files are skipped. */
final class TreeFiles
{
	/**
	 * @param  list<string> $paths     paths relative to the root: a file or directory
	 * @param  list<string> $skipPrefix prefixes of relative paths to exclude
	 * @return list<string> relative file paths in alphabetical order
	 */
	public static function list(string $root, array $paths, array $skipPrefix = [], string $extension = ''): array
	{
		$out = [];
		foreach ($paths as $rel) {
			$abs = $root . '/' . $rel;
			if (is_file($abs)) {
				$out[] = $rel;
			} elseif (is_dir($abs)) {
				self::walk($root, $rel, $out);
			}
		}
		$out = array_values(array_unique($out));
		$out = array_values(array_filter($out, static function (string $rel) use ($skipPrefix, $extension): bool {
			foreach ($skipPrefix as $prefix) {
				if ($rel === $prefix || str_starts_with($rel, rtrim($prefix, '/') . '/')) {
					return false;
				}
			}
			return $extension === '' || str_ends_with($rel, $extension);
		}));
		sort($out, SORT_STRING);
		return $out;
	}

	/**
	 * @param list<string> $out
	 */
	private static function walk(string $root, string $rel, array &$out): void
	{
		$names = scandir($root . '/' . $rel);
		foreach ($names === false ? [] : $names as $name) {
			if ($name[0] === '.') {
				continue;
			}
			$child = $rel . '/' . $name;
			if (is_dir($root . '/' . $child) && ! is_link($root . '/' . $child)) {
				self::walk($root, $child, $out);
			} elseif (is_file($root . '/' . $child)) {
				$out[] = $child;
			}
		}
	}

	/** Removes a directory and all its contents; links are removed as links and are not traversed. If the directory is absent, does nothing. */
	public static function remove(string $dir): void
	{
		if (! is_dir($dir) || is_link($dir)) {
			return;
		}
		foreach (scandir($dir) ?: [] as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}
			$path = $dir . '/' . $item;
			is_dir($path) && ! is_link($path) ? self::remove($path) : unlink($path);
		}
		rmdir($dir);
	}

	/**
	 * All files in the directory recursively (including hidden files), with paths relative to it, in alphabetical order.
	 *
	 * @return list<string>
	 */
	public static function listAll(string $dir): array
	{
		$base = rtrim($dir, '/');
		$out  = [];
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $info) {
			if ($info->isFile() || $info->isLink()) {
				$out[] = substr($info->getPathname(), strlen($base) + 1);
			}
		}
		sort($out, SORT_STRING);
		return $out;
	}
}

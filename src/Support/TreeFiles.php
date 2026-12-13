<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/** Traverses the file tree: the sole traversal owner for scanners. Hidden directories and files are skipped. */
final class TreeFiles
{
	/**
	 * The files of the repository at $root — what git tracks (`git ls-files`), in git's order. An installation next to the
	 * sources (`vendor/`, `node_modules/`, `tools/dev/vendor/`) is not the repository's and is never listed, without a list of
	 * names to skip: a scanner of «the product's files» asks this instead of walking the disk (a walk with
	 * hand-kept exclusions scanned the tool installation once the tools moved to tools/dev).
	 *
	 * @return list<string> relative paths
	 * @throws \RuntimeException when $root is not a git repository or git is unavailable — the scan cannot be done honestly
	 */
	public static function tracked(string $root): array
	{
		$listed = Process::runSplit([ 'git', '-C', $root, 'ls-files', '-z' ]);
		if ($listed['code'] !== 0) {
			throw new \RuntimeException("{$root} is not a git repository or git is unavailable; the check cannot be done");
		}

		return array_values(array_filter(explode("\0", $listed['stdout']), static fn (string $path): bool => $path !== ''));
	}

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

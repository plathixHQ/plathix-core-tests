<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

/** Engine files and ranges of changed lines for scope changed. */
final class Scope
{
	/**
	 * @param  list<string> $exclude files or directories (relative to the root) that are not part of the scope
	 * @return list<string> relative .php paths of the engine
	 */
	public static function files(string $root, string $paths, array $exclude = []): array
	{
		$files = [];
		foreach (explode(',', $paths) as $rel) {
			$rel = trim($rel);
			$abs = $root . '/' . $rel;
			if (is_file($abs)) {
				$files[] = $rel;
			} elseif (is_dir($abs)) {
				$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($abs, \FilesystemIterator::SKIP_DOTS));
				foreach ($it as $file) {
					if ($file->isFile() && $file->getExtension() === 'php') {
						$files[] = ltrim(substr($file->getPathname(), strlen($root)), '/');
					}
				}
			}
		}
		// PSR-4 roots may nest (`src/` and `src/Modules/`): a file reached through two of them is one file.
		$files = array_values(array_filter(array_unique($files), static function (string $f) use ($exclude): bool {
			foreach ($exclude as $e) {
				if ($f === $e || str_starts_with($f, $e . '/')) {
					return false;
				}
			}
			return true;
		}));
		sort($files);
		return $files;
	}

	/**
	 * @return array<string,list<array{0:int,1:int}>> file → ranges of lines changed relative to the base
	 * @throws CannotRun
	 */
	public static function changedRanges(Options $o): array
	{
		$cmd  = 'git -C ' . escapeshellarg($o->root) . ' merge-base ' . escapeshellarg($o->base) . ' HEAD 2>&1';
		$base = trim((string) shell_exec($cmd));
		if (!preg_match('/^[0-9a-f]{40}$/', $base)) {
			throw new CannotRun("--scope changed: no base {$o->base} (git merge-base): {$base}");
		}
		// `exec`, not `shell_exec`: a diff with no changes is empty output, and `shell_exec` answers null for it — that is "no change", not a failure.
		exec('git -C ' . escapeshellarg($o->root) . ' diff -U0 --no-color ' . escapeshellarg($base) . ' -- ' . implode(' ', array_map('escapeshellarg', array_map('trim', explode(',', $o->paths)))) . ' 2>&1', $diffLines, $diffRc);
		if ($diffRc !== 0) {
			throw new CannotRun('git diff failed to execute: ' . implode(' ', array_slice($diffLines, 0, 3)));
		}
		$diff = implode("\n", $diffLines);
		$ranges  = [];
		$current = null;
		foreach (explode("\n", $diff) as $line) {
			if (str_starts_with($line, '+++ b/')) {
				$current = substr($line, 6);
			} elseif ($current !== null && preg_match('/^@@ -\S+ \+(\d+)(?:,(\d+))? @@/', $line, $m)) {
				$count = ($m[2] ?? '') === '' ? 1 : (int) $m[2];
				$from  = (int) $m[1];
				$ranges[$current][] = [$from, $from + max($count, 1) - 1];
			}
		}
		return $ranges;
	}
}

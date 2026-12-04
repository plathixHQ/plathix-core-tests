<?php

declare(strict_types=1);

namespace Plathix\DevBin\SnapshotComposition;

use Plathix\DevBin\Runnable;

/**
 * CLI `verify-snapshot-composition <snapshot> <publication profile>`: the public mirror snapshot contains only declared items. Each
 * entry is a regular file (a symlink or special file with a valid name would pass the name check), lies in `snapshot_paths`,
 * among the `generated` keys or in `bin/`, and is not under `exclude_paths` or `purge`.
 * Exit: 0 — composition is valid; 1 — violations (all are listed); 2 — cannot determine (snapshot or files in it are missing, profile was not read).
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 2) {
			fwrite($err, "Usage: verify-snapshot-composition <snapshot> <publication profile>\n");
			return 2;
		}
		[ $stage, $profileFile ] = $args;
		$stage   = rtrim($stage, '/');
		$raw     = is_file($profileFile) ? file_get_contents($profileFile) : false;
		$profile = $raw === false ? null : json_decode($raw, true);
		if (! is_array($profile) || ! is_array($profile['snapshot_paths'] ?? null) || $profile['snapshot_paths'] === []) {
			fwrite($err, "verify-snapshot-composition: publication profile was not read or snapshot_paths is empty: {$profileFile}\n");
			return 2;
		}
		$allowed  = array_merge($this->strings($profile['snapshot_paths']), array_keys(is_array($profile['generated'] ?? null) ? $profile['generated'] : []), [ 'bin' ]);
		$excluded = array_merge($this->strings($profile['exclude_paths'] ?? []), $this->strings($profile['purge'] ?? []));
		if (! is_dir($stage)) {
			fwrite($err, "verify-snapshot-composition: snapshot is missing: {$stage}\n");
			return 2;
		}
		$bad   = [];
		$count = 0;
		$it    = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($stage, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
		foreach ($it as $entry) {
			if (! $entry instanceof \SplFileInfo || ( $entry->isDir() && ! $entry->isLink() )) {
				continue;
			}
			++$count;
			$rel = substr($entry->getPathname(), strlen($stage) + 1);
			if ($entry->isLink() || ! $entry->isFile()) {
				$bad[] = "not a regular file (symlink or special file): {$rel}";
				continue;
			}
			if (! $this->under($rel, $allowed)) {
				$bad[] = "not in the declared composition: {$rel}";
			} elseif ($this->under($rel, $excluded)) {
				$bad[] = "under an excluded path: {$rel}";
			}
		}
		if ($count === 0) {
			fwrite($err, "verify-snapshot-composition: snapshot contains no files — nothing to verify; this is not ‘valid’.\n");
			return 2;
		}
		foreach ($bad as $line) {
			fwrite($err, 'BLOCKED: ' . $line . "\n");
		}
		if ($bad !== []) {
			return 1;
		}
		fwrite($out, "snapshot composition holds ({$count} files).\n");
		return 0;
	}

	/**
	 * @param  mixed $v
	 * @return list<string>
	 */
	private function strings($v): array
	{
		return is_array($v) ? array_values(array_filter($v, static fn ($s): bool => is_string($s) && $s !== '')) : [];
	}

	/** @param list<string> $paths */
	private function under(string $rel, array $paths): bool
	{
		foreach ($paths as $p) {
			if ($rel === $p || str_starts_with($rel, $p . '/')) {
				return true;
			}
		}
		return false;
	}
}

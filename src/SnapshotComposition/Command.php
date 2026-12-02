<?php

declare(strict_types=1);

namespace Plathix\DevBin\SnapshotComposition;

use Plathix\DevBin\Runnable;

/**
 * CLI `verify-snapshot-composition <снимок> <профиль публикации>`: в снимке публичного зеркала только объявленное. Каждая
 * запись — обычный файл (ссылка или особый файл с законным именем прошли бы проверку по имени), лежит в `snapshot_paths`,
 * среди ключей `generated` или в `bin/`, не под `exclude_paths` и не под `purge`.
 * Выход: 0 — состав верен; 1 — нарушения (все перечисляются); 2 — судить нельзя (нет снимка или файлов в нём, профиль не прочитан).
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 2) {
			fwrite($err, "Usage: verify-snapshot-composition <снимок> <профиль публикации>\n");
			return 2;
		}
		[ $stage, $profileFile ] = $args;
		$stage   = rtrim($stage, '/');
		$raw     = is_file($profileFile) ? file_get_contents($profileFile) : false;
		$profile = $raw === false ? null : json_decode($raw, true);
		if (! is_array($profile) || ! is_array($profile['snapshot_paths'] ?? null) || $profile['snapshot_paths'] === []) {
			fwrite($err, "verify-snapshot-composition: профиль публикации не прочитан или snapshot_paths пуст: {$profileFile}\n");
			return 2;
		}
		$allowed  = array_merge($this->strings($profile['snapshot_paths']), array_keys(is_array($profile['generated'] ?? null) ? $profile['generated'] : []), [ 'bin' ]);
		$excluded = array_merge($this->strings($profile['exclude_paths'] ?? []), $this->strings($profile['purge'] ?? []));
		if (! is_dir($stage)) {
			fwrite($err, "verify-snapshot-composition: снимка нет: {$stage}\n");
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
				$bad[] = "не обычный файл (ссылка или особый): {$rel}";
				continue;
			}
			if (! $this->under($rel, $allowed)) {
				$bad[] = "не в объявленном составе: {$rel}";
			} elseif ($this->under($rel, $excluded)) {
				$bad[] = "под исключённым путём: {$rel}";
			}
		}
		if ($count === 0) {
			fwrite($err, "verify-snapshot-composition: в снимке нет файлов — проверять нечего, это не «верно».\n");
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

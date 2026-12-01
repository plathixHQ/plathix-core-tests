<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/** Обход файлов дерева: единственный владелец обхода для сканеров. Скрытые каталоги и файлы пропускаются. */
final class TreeFiles
{
	/**
	 * @param  list<string> $paths     пути относительно корня: файл или каталог
	 * @param  list<string> $skipPrefix префиксы относительных путей, которые исключаются
	 * @return list<string> относительные пути файлов по алфавиту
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

	/** Удаляет каталог со всем содержимым; ссылки удаляются как ссылки, по ним не ходят. Нет каталога — ничего не делает. */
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
	 * Все файлы каталога рекурсивно (в том числе скрытые), пути относительно него, по алфавиту.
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

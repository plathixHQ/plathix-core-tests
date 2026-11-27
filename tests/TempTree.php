<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

/** Временное дерево теста: единственный помощник удаления каталога. */
final class TempTree
{
	public static function remove(string $dir): void
	{
		if (! is_dir($dir)) {
			return;
		}
		$items = scandir($dir);
		foreach ($items === false ? [] : $items as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}
			$path = $dir . '/' . $item;
			is_dir($path) && ! is_link($path) ? self::remove($path) : unlink($path);
		}
		rmdir($dir);
	}
}

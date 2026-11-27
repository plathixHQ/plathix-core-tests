<?php

declare(strict_types=1);

namespace Plathix\DevBin\PublishedBinComments;

use Plathix\DevBin\Runnable;


/**
 * CLI гейта «комментарии опубликованных bin/* не называют PRO».
 *
 * Использование: `check-published-bin-comments --free-root=<корень Free> <скрипт-публикации> <каталог-bin> [<каталог-bin> ...]`.
 * Выход: 0 — нарушений нет; 1 — есть (строка «имя:строка: текст» на нарушение); 2 — проверку честно не выполнить.
 */
final class Command implements Runnable
{
	/**
	 * @param list<string> $args
	 * @param resource     $out
	 * @param resource     $err
	 */
	public function run(array $args, $out, $err): int
	{
		$freeRoot = null;
		$rest     = [];
		foreach ($args as $arg) {
			if (str_starts_with($arg, '--free-root=')) {
				$freeRoot = substr($arg, strlen('--free-root='));
			} else {
				$rest[] = $arg;
			}
		}
		if ($freeRoot === null || count($rest) < 2) {
			fwrite($err, "Usage: check-published-bin-comments --free-root=<корень Free> <скрипт-публикации> <каталог-bin> [<каталог-bin> ...]\n");
			return 2;
		}
		try {
			$scanner    = new Scanner(ProNameRule::fromFreeRoot($freeRoot));
			$violations = $scanner->scan($rest[0], array_slice($rest, 1));
		} catch (\RuntimeException $e) {
			fwrite($err, 'check-published-bin-comments: ' . $e->getMessage() . "\n");
			return 2;
		}
		foreach ($violations as $row) {
			fwrite($out, $row . "\n");
		}
		return $violations === [] ? 0 : 1;
	}
}

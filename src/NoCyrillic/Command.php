<?php

declare(strict_types=1);

namespace Plathix\DevBin\NoCyrillic;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\TreeFiles;

/**
 * Гейт «в публикуемых скриптах нет кириллицы»: `verify-no-cyrillic <каталог> [--exempt=<путь от каталога>]...`.
 *
 * Скрипты, которые уезжают в открытый репозиторий, пишутся по-английски: любой текстовый файл каталога с кириллицей —
 * находка (имя файла и строки). Исключения именуются явно (`--exempt`) и несут причину в вызывающем профиле. Двоичные
 * файлы (с нулевым байтом) и файлы не в UTF-8 не просматриваются. Выход: 0 — чисто; 1 — есть кириллица; 2 — нет каталога.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		$exempt = [];
		$pos    = [];
		foreach ($args as $arg) {
			if (str_starts_with($arg, '--exempt=')) {
				$exempt[] = substr($arg, 9);
			} else {
				$pos[] = $arg;
			}
		}
		if (count($pos) !== 1 || ! is_dir($pos[0])) {
			fwrite($err, "Usage: verify-no-cyrillic <каталог> [--exempt=<путь>]...\n");
			return 2;
		}
		$dir      = rtrim($pos[0], '/');
		$offender = [];
		foreach (TreeFiles::listAll($dir) as $rel) {
			if (in_array($rel, $exempt, true)) {
				continue;
			}
			$text = (string) file_get_contents($dir . '/' . $rel);
			if (str_contains($text, "\0") || ! mb_check_encoding($text, 'UTF-8')) {
				continue;
			}
			$hits = [];
			foreach (explode("\n", $text) as $n => $line) {
				if (preg_match('/\p{Cyrillic}/u', $line) === 1) {
					$hits[] = ( $n + 1 ) . ':' . $line;
				}
			}
			if ($hits !== []) {
				$offender[] = $rel;
				fwrite($err, "BLOCKED: Cyrillic in a shipped bin/ script: {$rel}\n" . implode("\n", $hits) . "\n");
			}
		}
		if ($offender !== []) {
			fwrite($err, 'BLOCKED: ' . count($offender) . " shipped bin/ script(s) carry Cyrillic. Translate them, or add a named exception (--exempt) with the reason.\n");
			return 1;
		}
		return 0;
	}
}

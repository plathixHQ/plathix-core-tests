<?php

declare(strict_types=1);

namespace Plathix\DevBin\I18nDuplicateComments;

use Plathix\DevBin\Runnable;


/**
 * CLI гейта дублей комментариев переводчика:
 * `check-i18n-duplicate-translator-comments (--repo=<корень репозитория> | <каталог-источник> ...)`.
 * С `--repo` каталоги берутся из `source_paths` файла `bin/build-i18n.config.json` репозитория (единственный
 * владелец списка). Выход: 0 — конфликтов нет; 1 — есть; 2 — нет аргументов, конфига или каталога.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		$roots = [];
		foreach ($args as $arg) {
			if (str_starts_with($arg, '--repo=')) {
				$repo   = rtrim(substr($arg, strlen('--repo=')), '/');
				$config = json_decode((string) @file_get_contents($repo . '/bin/build-i18n.config.json'), true);
				$paths  = is_array($config) && is_array($config['source_paths'] ?? null) ? $config['source_paths'] : [];
				foreach ($paths as $path) {
					if (is_string($path)) {
						$roots[] = $repo . '/' . $path;
					}
				}
			} else {
				$roots[] = $arg;
			}
		}
		if ($roots === []) {
			fwrite($err, "Usage: check-i18n-duplicate-translator-comments (--repo=<корень> | <каталог-источник> ...)\n");
			return 2;
		}
		try {
			$conflicts = ( new Scanner() )->conflicts($roots);
		} catch (\RuntimeException $e) {
			fwrite($err, 'check-i18n-duplicate-translator-comments: ' . $e->getMessage() . "\n");
			return 2;
		}
		foreach ($conflicts as $msgid => $rows) {
			fwrite($err, "\nDUPLICATE TRANSLATOR COMMENT for msgid " . $msgid . ")\n");
			foreach ($rows as $row) {
				fwrite($err, '  ' . $row['file'] . ':' . $row['line'] . ': ' . $row['comment'] . "\n");
			}
		}
		return $conflicts === [] ? 0 : 1;
	}
}

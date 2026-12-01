<?php

declare(strict_types=1);

namespace Plathix\DevBin\ScoperAutoload;

use Plathix\DevBin\Runnable;

/**
 * Гейт безопасности автозагрузки после scoper: `verify-scoper-autoload <каталог stage> [--allow=<имя>]...`.
 *
 * `vendor/scoper-autoload.php` объявляет глобальные псевдонимы функций изолированных библиотек. Имя, которое совпало с
 * функцией ядра WordPress, подменило бы её в рабочей среде. Поэтому каждое `function_exists('имя')` в этом файле должно
 * быть в списке разрешённых (`--allow`, по умолчанию `sysexit`); иначе имя либо принадлежит изолированной библиотеке и его
 * добавляют в список, либо оно попадает в `exclude-functions` конфигурации scoper. Нет файла — проверять нечего (код 0).
 * Выход: 0 — чисто; 1 — есть лишние имена; 2 — аргументы.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		$allowed = [];
		$pos     = [];
		foreach ($args as $arg) {
			if (str_starts_with($arg, '--allow=')) {
				$allowed[] = substr($arg, 8);
			} else {
				$pos[] = $arg;
			}
		}
		if (count($pos) !== 1) {
			fwrite($err, "Usage: verify-scoper-autoload <каталог stage> [--allow=<имя>]...\n");
			return 2;
		}
		$allowed = $allowed === [] ? [ 'sysexit' ] : $allowed;
		$file    = rtrim($pos[0], '/') . '/vendor/scoper-autoload.php';
		if (! is_file($file)) {
			return 0;
		}
		preg_match_all('/function_exists\(\'([a-zA-Z_][a-zA-Z0-9_]*)\'\)/', (string) file_get_contents($file), $m);
		$leaked = array_values(array_diff(array_unique($m[1]), $allowed));
		sort($leaked, SORT_STRING);
		if ($leaked === []) {
			return 0;
		}
		fwrite($err, "SCOPER LEAK: vendor/scoper-autoload.php declares global aliases outside the allowlist:\n");
		foreach ($leaked as $name) {
			fwrite($err, "  - {$name}\n");
		}
		fwrite($err, "This substitutes for core functions in the WP runtime. If the name genuinely belongs to the\nisolated library, add it to the allowlist (--allow); otherwise add it to 'exclude-functions'\nin scoper.inc.php.\n");
		return 1;
	}
}

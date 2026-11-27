<?php

declare(strict_types=1);

namespace Plathix\DevBin\SafeHtmlEcho;

use Plathix\DevBin\Support\TreeFiles;

/**
 * Результат `wp_kses()` / `wp_kses_post()` доходит до вывода только через `SafeHtml`.
 *
 * Ось 1 — прямой `echo wp_kses(...)`, в том числе вызов, растянутый на несколько строк.
 * Ось 2 — функция, возвращающая результат `wp_kses()` и объявленная как `: string`; в окно смотрит пять
 * строк до `return`. Однострочная сигнатура с `return` в той же строке окном не ловится — это известный
 * предел проверки, а не тихая дыра.
 * Исключены: каталог `tests/` в корне и файлы `<каталог>/SafeHtml.php` на один уровень от корня.
 */
final class Gate
{
	public const ECHO_PATTERN = '/echo\s+wp_kses(_post)?\s*\(/';

	public const RETURN_PATTERN = '/return wp_kses(_post)?\(/';

	public const SIGNATURE_PATTERN = '/:\s*string\s*\{/';

	/** Строк контекста до `return`. */
	public const WINDOW = 5;

	/**
	 * @return array{echo:list<string>,returns:list<string>} находки «путь:строка:текст» по осям
	 * @throws \RuntimeException корень не каталог или файл не читается
	 */
	public function scan(string $root): array
	{
		if (! is_dir($root)) {
			throw new \RuntimeException('not a directory: ' . $root);
		}
		$echo    = [];
		$returns = [];
		foreach ($this->files($root) as $rel) {
			if (! preg_match('/\.(php|phtml)$/', $rel) || preg_match('#^[^/]+/SafeHtml\.php$#', $rel) === 1) {
				continue;
			}
			$text = @file_get_contents($root . '/' . $rel);
			if ($text === false) {
				throw new \RuntimeException('не прочитать ' . $rel);
			}
			$lines = explode("\n", $text);
			if (preg_match_all(self::ECHO_PATTERN, $text, $m, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($m[0] as [ , $offset ]) {
					$n      = substr_count($text, "\n", 0, (int) $offset);
					$echo[] = $rel . ':' . ( $n + 1 ) . ':' . $lines[ $n ];
				}
			}
			foreach ($lines as $i => $line) {
				if (preg_match(self::RETURN_PATTERN, $line) !== 1) {
					continue;
				}
				for ($k = max(0, $i - self::WINDOW); $k <= $i; ++$k) {
					if (preg_match(self::SIGNATURE_PATTERN, $lines[ $k ]) === 1) {
						$returns[] = $rel . ':' . ( $i + 1 ) . ':' . $line;
						break;
					}
				}
			}
		}
		return [ 'echo' => $echo, 'returns' => $returns ];
	}

	/**
	 * @return list<string> относительные пути файлов корня без `tests/`, `vendor/` и `node_modules/`
	 */
	private function files(string $root): array
	{
		$top = scandir($root);
		$out = [];
		foreach ($top === false ? [] : $top as $name) {
			if ($name[0] === '.' || in_array($name, [ 'tests', 'vendor', 'node_modules' ], true)) {
				continue;
			}
			array_push($out, ...TreeFiles::list($root, [ $name ]));
		}
		return $out;
	}
}

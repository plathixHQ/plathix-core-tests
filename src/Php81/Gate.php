<?php

declare(strict_types=1);

namespace Plathix\DevBin\Php81;

/**
 * Совместимость с минимальной заявленной версией PHP (8.1) проверяется по образцам, а не через `php -l`:
 * `php -l` на интерпретаторе 8.2+ принимает синтаксис 8.2 как верный, и такая проверка мертва. Образцы
 * работают на любой версии интерпретатора. Список расширяемый: новая конструкция — новая строка {@see self::RULES}.
 */
final class Gate
{
	/**
	 * Правило: ключ → образец, многострочный ли, заголовок отказа (`%s` — метка файла) и образец вывода строк
	 * (если шире условия отказа).
	 *
	 * @var array<string,array{pattern:string,multiline:bool,title:string,show:string|null}>
	 */
	public const RULES = [
		'readonly-class'    => [
			'pattern'   => '/(^|[ \t\r\n\f\v])(readonly[ \t\r\n\f\v]+class|final[ \t\r\n\f\v]+readonly[ \t\r\n\f\v]+class|abstract[ \t\r\n\f\v]+readonly[ \t\r\n\f\v]+class)[ \t\r\n\f\v]/',
			'multiline' => false,
			'title'     => "class-level readonly (8.2+) in %s — use property-level 'public readonly':",
			'show'      => '/(readonly[ \t\r\n\f\v]+class)/',
		],
		'dnf'               => [
			'pattern'   => '/\([A-Za-z_][A-Za-z0-9_\\\\]*(&[A-Za-z_][A-Za-z0-9_\\\\]*)+\)\s*\|/',
			'multiline' => true,
			'title'     => 'DNF type (A&B)|C (8.2+) in %s — DNF types are unavailable on 8.1:',
			'show'      => null,
		],
		'standalone-return' => [
			'pattern'   => '/function\s+[A-Za-z_]*\s*\([^()]*\)\s*:\s*(null|true|false)\s*[{;]/',
			'multiline' => false,
			'title'     => 'standalone null/true/false return type (8.2+) in %s:',
			'show'      => null,
		],
		'standalone-param'  => [
			'pattern'   => '/\(\s*(null|true|false)\s+\$/',
			'multiline' => false,
			'title'     => 'standalone null/true/false parameter type (8.2+) in %s:',
			'show'      => null,
		],
	];

	/**
	 * @return list<array{rule:string,header:string,lines:list<string>}> нарушения файла; пусто — чисто
	 * @throws \RuntimeException файл не читается
	 */
	public function check(string $path, string $label): array
	{
		$text = @file_get_contents($path);
		if ($text === false) {
			throw new \RuntimeException('не прочитать ' . $path);
		}
		$found = [];
		foreach (self::RULES as $key => $rule) {
			$pattern = $rule['pattern'];
			$lines   = $rule['multiline'] ? $this->multiline($text, $pattern) : $this->perLine($text, $rule['show'] ?? $pattern);
			if ($lines === [] || ( ! $rule['multiline'] && ! $this->anyLine($text, $pattern) )) {
				continue;
			}
			$found[] = [ 'rule' => $key, 'header' => 'PHP81 FAIL: ' . sprintf($rule['title'], $label), 'lines' => $lines ];
		}
		return $found;
	}

	private function anyLine(string $text, string $pattern): bool
	{
		foreach (explode("\n", $text) as $line) {
			if (preg_match($pattern, $line) === 1) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return list<string>
	 */
	private function perLine(string $text, string $pattern): array
	{
		$rows = [];
		foreach (explode("\n", $text) as $i => $line) {
			if (preg_match($pattern, $line) === 1) {
				$rows[] = ( $i + 1 ) . ':' . $line;
			}
		}
		// Если вывод идёт по более широкому образцу, чем условие отказа, условие проверяется отдельно.
		return $rows;
	}

	/**
	 * @return list<string>
	 */
	private function multiline(string $text, string $pattern): array
	{
		$rows = [];
		if (preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE) > 0) {
			$all = explode("\n", $text);
			foreach ($m[0] as [ $match, $offset ]) {
				$first = substr_count($text, "\n", 0, (int) $offset);
				$last  = $first + substr_count((string) $match, "\n");
				for ($i = $first; $i <= $last; ++$i) {
					$rows[] = ( $i + 1 ) . ':' . $all[ $i ];
				}
			}
		}
		return $rows;
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\Php81Lint;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Process;

/**
 * CLI `php81-lint [<файл> ...]` (замена `php81-lint.py`): настоящий разбор PHP на минимальной заявленной версии 8.1 —
 * интерпретатор сам отвергает конструкции 8.2+, которых не знает список шаблонов. Проверяется версия файла в индексе (то,
 * что уйдёт в коммит). Без аргументов — все staged `*.php`, кроме `vendor/`. Интерпретатор: `PLX_PHP81` или `php8.1` из PATH;
 * без него (или если это не 8.1) разбор невозможен, и это ошибка, а не молчаливый пропуск.
 * Выход: 0 — всё разбирается; 1 — синтаксическая ошибка (имя файла и первая строка вывода); 2 — проверить нельзя.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		try {
			$php = $this->interpreter();
		} catch (\RuntimeException $e) {
			fwrite($err, 'php81-lint: ' . $e->getMessage() . "\n");
			return 2;
		}
		$files = $args;
		if ($files === []) {
			$names = Process::run([ 'git', 'diff', '--cached', '--name-only', '--diff-filter=ACMR', '-z' ]);
			if ($names['code'] !== 0) {
				fwrite($err, 'php81-lint: git diff не выполнился: ' . trim($names['output']) . "\n");
				return 2;
			}
			$files = array_values(array_filter(explode("\0", $names['output']), static fn (string $p): bool => str_ends_with($p, '.php') && ! str_starts_with($p, 'vendor/')));
		}
		$bad = 0;
		foreach ($files as $path) {
			$blob = Process::run([ 'git', 'show', ':' . $path ]);
			if ($blob['code'] !== 0) {
				fwrite($err, "php81-lint: {$path}: нет в индексе\n");
				return 2;
			}
			$lint = Process::run([ $php, '-l' ], null, [], $blob['output']);
			if ($lint['code'] !== 0) {
				$bad++;
				fwrite($err, "php81-lint: {$path}: " . $this->firstError($lint['output']) . "\n");
			}
		}
		if ($bad > 0) {
			return 1;
		}
		fwrite($out, 'php81-lint: OK — ' . count($files) . " файл(ов) разбираются на PHP 8.1\n");
		return 0;
	}

	/** @throws \RuntimeException */
	private function interpreter(): string
	{
		$candidate = (string) getenv('PLX_PHP81');
		if ($candidate === '') {
			$which     = Process::run([ 'which', 'php8.1' ]);
			$candidate = $which['code'] === 0 ? trim($which['output']) : '';
		}
		if ($candidate === '') {
			throw new \RuntimeException('не найден php8.1 (PLX_PHP81 или PATH): без него синтаксис 8.1 не проверить');
		}
		try {
			$ver = Process::run([ $candidate, '-r', 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;' ]);
		} catch (\RuntimeException $e) {
			throw new \RuntimeException($candidate . ' не запускается: ' . $e->getMessage());
		}
		if ($ver['code'] !== 0 || trim($ver['output']) !== '8.1') {
			throw new \RuntimeException($candidate . ' — это PHP ' . ( trim($ver['output']) === '' ? '?' : trim($ver['output']) ) . ', а нужен 8.1: разбор на другой версии ничего не доказывает');
		}
		return $candidate;
	}

	private function firstError(string $text): string
	{
		foreach (explode("\n", $text) as $line) {
			if (trim($line) !== '' && ! str_starts_with($line, 'No syntax errors')) {
				return trim($line);
			}
		}
		return 'без текста';
	}
}

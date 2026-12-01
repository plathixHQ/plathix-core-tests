<?php

declare(strict_types=1);

namespace Plathix\DevBin\CssFlatRoot;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Process;

/**
 * CLI `check-css-flat-root <корень> <файл> [<диапазон diff>]` (замена `check-css-flat-root.sh`): в добавленных строках
 * файла новый плоский многословный класс `.plathix-слово-слово` допустим, только если такая строка уже встречается
 * в отслеживаемых `*.css`/`*.php`/`*.js` базового состояния (`HEAD`, а для диапазона `<base>..<head>` — `<base>`). Однословный root проходит всегда (имя обрывается на `__`, поэтому BEM-элемент однословного блока тоже); модификатор (`--…`) отбрасывается. Диапазон по умолчанию — индекс (`--cached`).
 * Выход: 0 — новых плоских классов нет; 1 — найдены; 2 — git не выполнился.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) < 2 || count($args) > 3) {
			fwrite($err, "Usage: check-css-flat-root <корень репозитория> <файл> [<диапазон diff>]\n");
			return 2;
		}
		[ $root, $file ] = [ rtrim($args[0], '/'), $args[1] ];
		$range           = $args[2] ?? '--cached';
		$base            = str_contains($range, '..') ? substr($range, 0, (int) strpos($range, '..')) : 'HEAD';
		$diff            = Process::run([ 'git', '-C', $root, 'diff', $range, '--', $file ]);
		if ($diff['code'] !== 0) {
			fwrite($err, 'check-css-flat-root: git diff не выполнился: ' . trim($diff['output']) . "\n");
			return 2;
		}
		$report = [];
		foreach (explode("\n", $diff['output']) as $line) {
			if (! str_starts_with($line, '+') || str_starts_with($line, '+++')) {
				continue;
			}
			preg_match_all('/\.plathix-[a-zA-Z0-9]+(?:-[a-zA-Z0-9]+)*/', $line, $m);
			foreach (array_unique($m[0]) as $dotted) {
				$cls = (string) preg_replace('/--.*$/', '', substr($dotted, 1));
				if (preg_match('/^plathix-[a-zA-Z0-9]+$/', $cls) === 1 || isset($report[ $cls ])) {
					continue;
				}
				$seen = Process::run([ 'git', '-C', $root, 'grep', '-qF', '-e', $cls, $base, '--', '*.css', '*.php', '*.js' ]);
				if ($seen['code'] === 0) {
					continue;
				}
				if ($seen['code'] !== 1) {
					fwrite($err, 'check-css-flat-root: поиск по базовому состоянию не выполнился: ' . trim($seen['output']) . "\n");
					return 2;
				}
				$report[ $cls ] = "  {$file}: .{$cls}";
			}
		}
		if ($report !== []) {
			fwrite($err, "check-css-flat-root: новый плоский plathix-класс, нигде не встречается в базовом состоянии:\n\n" . implode("\n", $report) . "\n\nЕсли это BEM-элемент существующего блока — используй __ (plathix-<block>__<element>).\nЕсли это новый самостоятельный root-block — используй однословное имя (plathix-<word>).\n");
			return 1;
		}
		return 0;
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\JsTicketLeak;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Process;

/**
 * CLI `check-js-ticket-leak <корень> [<диапазон diff>]` (замена `check-js-ticket-leak.sh`): в добавленных строках
 * `resources/js/**.js` (кроме `__tests__`) не должно быть метки тикета (идентификатор пакета или номер задачи) вне JS-комментариев:
 * терсер режет только комментарии, а метка в строковом литерале или шаблоне уедет в прод-бандл. Диапазон по умолчанию — индекс (`--cached`).
 * Выход: 0 — чисто; 1 — найдены метки; 2 — git не выполнился.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) < 1 || count($args) > 2) {
			fwrite($err, "Usage: check-js-ticket-leak <корень репозитория> [<диапазон diff>]\n");
			return 2;
		}
		$root = rtrim($args[0], '/');
		$diff = $args[1] ?? '--cached';
		$names = Process::run([ 'git', '-C', $root, 'diff', $diff, '--name-only', '--diff-filter=ACMT' ]);
		if ($names['code'] !== 0) {
			fwrite($err, 'check-js-ticket-leak: git diff не выполнился: ' . trim($names['output']) . "\n");
			return 2;
		}
		$report = [];
		foreach (explode("\n", trim($names['output'])) as $file) {
			if (preg_match('~^resources/js/.*\.js$~', $file) !== 1 || str_contains($file, '/__tests__/')) {
				continue;
			}
			$patch = Process::run([ 'git', '-C', $root, 'diff', $diff, '--', $file ]);
			if ($patch['code'] !== 0) {
				fwrite($err, 'check-js-ticket-leak: git diff не выполнился для ' . $file . "\n");
				return 2;
			}
			foreach (explode("\n", $patch['output']) as $line) {
				if (! str_starts_with($line, '+') || str_starts_with($line, '+++')) {
					continue;
				}
				$trimmed = preg_replace('/^\+\s*/', '', $line) ?? '';
				if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '*')) {
					continue;
				}
				if (preg_match('/(PLX-[A-Z0-9]+-[A-Za-z0-9-]+|issue #[0-9]+)/', $line) === 1) {
					$report[] = "  {$file}: {$trimmed}";
				}
			}
		}
		if ($report !== []) {
			fwrite($err, "\ncheck-js-ticket-leak: добавленный JS содержит тикет-метку (идентификатор пакета или номер задачи) внутри строки/шаблона — уедет в собранный прод-бандл.\nОбычные // и /* */ комментарии не блокируются (терсер их режет).\nСовпадения:\n" . implode("\n", $report) . "\n");
			return 1;
		}
		return 0;
	}
}

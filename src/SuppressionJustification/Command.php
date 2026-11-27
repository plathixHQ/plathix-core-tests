<?php

declare(strict_types=1);

namespace Plathix\DevBin\SuppressionJustification;

use Plathix\DevBin\Runnable;


/**
 * CLI гейта обоснования подавлений: `check-suppression-justification <корень репозитория> [<диапазон diff>]`.
 * Без диапазона — индекс (`--cached`). Выход: 0 — чисто; 1 — новое подавление без причины или запрещённая legacy-форма;
 * 2 — git не отдал diff (проверку честно не выполнить).
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if ($args === [] || count($args) > 2) {
			fwrite($err, "Usage: check-suppression-justification <корень репозитория> [<диапазон diff>]\n");
			return 2;
		}
		$range = $args[1] ?? '--cached';
		$proc  = proc_open(
			[ 'git', '-C', $args[0], 'diff', $range, '-U0', '--diff-filter=ACMT' ],
			[ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ],
			$pipes
		);
		if (! is_resource($proc)) {
			fwrite($err, "check-suppression-justification: git не запустился\n");
			return 2;
		}
		$diff   = (string) stream_get_contents($pipes[1]);
		$stderr = (string) stream_get_contents($pipes[2]);
		if (proc_close($proc) !== 0) {
			fwrite($err, 'check-suppression-justification: git diff не выполнен: ' . trim($stderr) . "\n");
			return 2;
		}
		$found = ( new Gate() )->check($diff);
		if ($found['suppressions'] === [] && $found['legacy'] === []) {
			return 0;
		}
		fwrite($err, "\ncheck-suppression-justification: новое phpcs-подавление без объяснения причины (или запрещённая legacy-директива). Для phpcs:ignore/disable допиши ' -- <почему подавление верно>' со ссылкой на механизм защиты в коде. Legacy @codingStandardsIgnore* не несёт поля причины — замени на phpcs:ignore с обоснованием. Если причины нет — чини код, а не комментарий.\n");
		fwrite($err, 'Строки:' . implode('', array_map(static fn (string $row): string => "\n  " . $row, $found['suppressions'])));
		fwrite($err, implode('', array_map(static fn (string $row): string => '  ' . $row . "\n", $found['legacy'])) . "\n");
		return 1;
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\SuppressionJustification;

use Plathix\DevBin\Runnable;


/**
 * CLI suppression-justification gate: `check-suppression-justification <repository root> [<diff range>]`.
 * Without a range — the index (`--cached`). Exit: 0 — clean; 1 — new suppression without a reason or a forbidden legacy form;
 * 2 — git did not provide a diff (the check cannot be performed reliably).
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if ($args === [] || count($args) > 2) {
			fwrite($err, "Usage: check-suppression-justification <repository root> [<diff range>]\n");
			return 2;
		}
		$range = $args[1] ?? '--cached';
		$proc  = proc_open(
			[ 'git', '-C', $args[0], 'diff', $range, '-U0', '--diff-filter=ACMT' ],
			[ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ],
			$pipes
		);
		if (! is_resource($proc)) {
			fwrite($err, "check-suppression-justification: git did not start\n");
			return 2;
		}
		$diff   = (string) stream_get_contents($pipes[1]);
		$stderr = (string) stream_get_contents($pipes[2]);
		if (proc_close($proc) !== 0) {
			fwrite($err, 'check-suppression-justification: git diff failed: ' . trim($stderr) . "\n");
			return 2;
		}
		$found = ( new Gate() )->check($diff);
		if ($found['suppressions'] === [] && $found['legacy'] === []) {
			return 0;
		}
		fwrite($err, "\ncheck-suppression-justification: new phpcs suppression without an explanation (or a forbidden legacy directive). For phpcs:ignore/disable, add ' -- <why the suppression is valid>' with a reference to the protection mechanism in the code. Legacy @codingStandardsIgnore* has no reason field — replace it with phpcs:ignore and a justification. If there is no reason — fix the code, not the comment.\n");
		fwrite($err, 'Lines:' . implode('', array_map(static fn (string $row): string => "\n  " . $row, $found['suppressions'])));
		fwrite($err, implode('', array_map(static fn (string $row): string => '  ' . $row . "\n", $found['legacy'])) . "\n");
		return 1;
	}
}

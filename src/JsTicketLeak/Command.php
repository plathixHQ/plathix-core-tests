<?php

declare(strict_types=1);

namespace Plathix\DevBin\JsTicketLeak;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Process;

/**
 * CLI `check-js-ticket-leak <repository root> [<diff range>]` (replacement for `check-js-ticket-leak.sh`): added lines in
 * `resources/js/**.js` (except `__tests__`) must not contain a ticket marker (package identifier or issue number) outside JS comments:
 * the minifier strips only comments, while a marker in a string literal or template will end up in the production bundle. The default range is the index (`--cached`).
 * Exit codes: 0 — clean; 1 — markers found; 2 — git failed to run.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) < 1 || count($args) > 2) {
			fwrite($err, "Usage: check-js-ticket-leak <repository root> [<diff range>]\n");
			return 2;
		}
		$root = rtrim($args[0], '/');
		$diff = $args[1] ?? '--cached';
		$names = Process::run([ 'git', '-C', $root, 'diff', $diff, '--name-only', '--diff-filter=ACMT' ]);
		if ($names['code'] !== 0) {
			fwrite($err, 'check-js-ticket-leak: git diff failed to run: ' . trim($names['output']) . "\n");
			return 2;
		}
		$report = [];
		foreach (explode("\n", trim($names['output'])) as $file) {
			if (preg_match('~^resources/js/.*\.js$~', $file) !== 1 || str_contains($file, '/__tests__/')) {
				continue;
			}
			$patch = Process::run([ 'git', '-C', $root, 'diff', $diff, '--', $file ]);
			if ($patch['code'] !== 0) {
				fwrite($err, 'check-js-ticket-leak: git diff failed to run for ' . $file . "\n");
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
			fwrite($err, "\ncheck-js-ticket-leak: added JS contains a ticket marker (package identifier or issue number) inside a string/template — it will end up in the production bundle.\nRegular // and /* */ comments are not blocked (the minifier strips them).\nMatches:\n" . implode("\n", $report) . "\n");
			return 1;
		}
		return 0;
	}
}

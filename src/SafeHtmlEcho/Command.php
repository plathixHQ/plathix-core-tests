<?php

declare(strict_types=1);

namespace Plathix\DevBin\SafeHtmlEcho;

use Plathix\DevBin\Runnable;


/**
 * SafeHtml gate CLI: `check-safehtml-echo-gate <repository root>`.
 * Exit codes: 0 — no violations; 1 — violations found (findings in stderr); 2 — the check cannot be performed reliably.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 1) {
			fwrite($err, "Usage: check-safehtml-echo-gate <repository root>\n");
			return 2;
		}
		try {
			$found = ( new Gate() )->scan($args[0]);
		} catch (\RuntimeException $e) {
			fwrite($err, 'check-safehtml-echo-gate: ' . $e->getMessage() . "\n");
			return 2;
		}
		if ($found['echo'] !== []) {
			fwrite($err, "check-safehtml-echo-gate: direct echo of wp_kses()/wp_kses_post() found — route through SafeHtml::fromSanitizedHtml()->toString() instead:\n" . implode("\n", $found['echo']) . "\n");
		}
		if ($found['returns'] !== []) {
			fwrite($err, "check-safehtml-echo-gate: a function returning wp_kses()/wp_kses_post() result is typed ': string' — type it SafeHtml instead:\n" . implode("\n", $found['returns']) . "\n");
		}
		return $found['echo'] === [] && $found['returns'] === [] ? 0 : 1;
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\SafeHtmlEcho;

use Plathix\DevBin\Runnable;


/**
 * CLI гейта SafeHtml: `check-safehtml-echo-gate <корень репозитория>`.
 * Выход: 0 — нарушений нет; 1 — есть (находки в stderr); 2 — проверку честно не выполнить.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 1) {
			fwrite($err, "Usage: check-safehtml-echo-gate <корень репозитория>\n");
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

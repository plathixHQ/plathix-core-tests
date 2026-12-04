<?php

declare(strict_types=1);

namespace Plathix\DevBin\ManagedPlaceExit;

use Plathix\DevBin\Runnable;


/**
 * CLI scanner for the perimeter of managed places: `find-managed-place-exit --free-root=<Free with vendor> <root of the tree being checked>`.
 * Exit codes: 0 — no findings; 1 — findings (printed, followed by `path: src/…` for each named class); 2 — the scanner cannot operate.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		$free = null;
		$rest = [];
		foreach ($args as $arg) {
			str_starts_with($arg, '--free-root=') ? $free = substr($arg, strlen('--free-root=')) : $rest[] = $arg;
		}
		if ($free === null || count($rest) !== 1) {
			fwrite($err, "Usage: find-managed-place-exit --free-root=<Free> <root>\n");
			return 2;
		}
		try {
			$result = ( new Runner() )->run($free, $rest[0]);
		} catch (\RuntimeException $e) {
			fwrite($err, 'find-managed-place-exit: ' . $e->getMessage() . "\n");
			return 2;
		}
		foreach ($result['lines'] as $line) {
			fwrite($out, $line . "\n");
		}
		return $result['code'];
	}
}

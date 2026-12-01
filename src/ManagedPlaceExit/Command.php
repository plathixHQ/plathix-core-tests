<?php

declare(strict_types=1);

namespace Plathix\DevBin\ManagedPlaceExit;

use Plathix\DevBin\Runnable;


/**
 * CLI сканера периметра управляемых мест: `find-managed-place-exit --free-root=<Free с vendor> <корень проверяемого дерева>`.
 * Выход: 0 — находок нет; 1 — находки (печатаются, затем `path: src/…` каждого названного класса); 2 — сканер не может работать.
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
			fwrite($err, "Usage: find-managed-place-exit --free-root=<Free> <корень>\n");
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

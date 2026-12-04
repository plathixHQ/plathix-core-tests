<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use Plathix\DevBin\Runnable;

/** Runs a gate command with in-memory streams and returns the code, stdout, and stderr. */
final class CommandRunner
{
	/**
	 * @param list<string> $args
	 * @return array{0:int,1:string,2:string}
	 */
	public static function run(Runnable $command, array $args): array
	{
		$out = fopen('php://memory', 'w+');
		$err = fopen('php://memory', 'w+');
		if ($out === false || $err === false) {
			throw new \RuntimeException('no in-memory streams');
		}
		$rc = $command->run($args, $out, $err);
		rewind($out);
		rewind($err);
		return [ $rc, (string) stream_get_contents($out), (string) stream_get_contents($err) ];
	}
}

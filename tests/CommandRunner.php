<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use Plathix\DevBin\Runnable;

/** Запускает команду гейта с потоками в памяти и возвращает код, stdout и stderr. */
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
			throw new \RuntimeException('нет потоков в памяти');
		}
		$rc = $command->run($args, $out, $err);
		rewind($out);
		rewind($err);
		return [ $rc, (string) stream_get_contents($out), (string) stream_get_contents($err) ];
	}
}

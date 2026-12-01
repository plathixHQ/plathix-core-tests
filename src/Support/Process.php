<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/** Запуск внешней команды: единственное место, где гейты вызывают процессы. */
final class Process
{
	/**
	 * @param  list<string>          $command
	 * @param  array<string,string>  $env     добавка к окружению
	 * @param  string|null           $stdin   текст на стандартный ввод (иначе ввод пустой)
	 * @return array{code:int,output:string} код выхода и объединённый вывод (stdout, затем stderr)
	 * @throws \RuntimeException процесс не запустился
	 */
	public static function run(array $command, ?string $cwd = null, array $env = [], ?string $stdin = null): array
	{
		$proc = proc_open(
			$command,
			[ 0 => $stdin === null ? [ 'file', '/dev/null', 'r' ] : [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ],
			$pipes,
			$cwd,
			$env === [] ? null : array_merge(getenv(), $env)
		);
		if (! is_resource($proc)) {
			throw new \RuntimeException('не запустился: ' . $command[0]);
		}
		if ($stdin !== null) {
			fwrite($pipes[0], $stdin);
			fclose($pipes[0]);
		}
		$out = (string) stream_get_contents($pipes[1]);
		$err = (string) stream_get_contents($pipes[2]);
		return [ 'code' => proc_close($proc), 'output' => $out . $err ];
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use Plathix\DevBin\Support\CoreBin as SupportCoreBin;

/**
 * Runs the `core-bin` package script (build and release, JS on node) as an external program: the infrastructure tests live
 * here, in PHP, while the infrastructure itself lives in its own package. The package is searched for via the CORE_BIN
 * variable, then next to the repository (`../core-bin`) — see `Support\CoreBin`.
 */
final class CoreBin
{
	/**
	 * @param list<string>        $args
	 * @param array<string,string> $env additional environment variables
	 * @param string|null          $cwd working directory for the process
	 * @return array{0:int,1:string,2:string} exit code, stdout, stderr
	 */
	public static function run(string $script, array $args, array $env = [], ?string $cwd = null): array
	{
		$proc = proc_open(
			array_merge([ self::node(), SupportCoreBin::script($script) ], $args),
			[ 0 => [ 'file', '/dev/null', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ],
			$pipes,
			$cwd,
			$env === [] ? null : array_merge(getenv(), $env)
		);
		if (! is_resource($proc)) {
			throw new \RuntimeException('node failed to start');
		}
		$out = (string) stream_get_contents($pipes[1]);
		$err = (string) stream_get_contents($pipes[2]);
		return [ proc_close($proc), $out, $err ];
	}

	/**
	 * Absolute path to `node` from the PATH of the test process itself. Tests replace the child process PATH with a stub
	 * directory, while PHP 8.1 looks up a program by name in the new environment's PATH — `node` would not be found there (code 127).
	 */
	public static function node(): string
	{
		foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
			if ($dir !== '' && is_file($dir . '/node') && is_executable($dir . '/node')) {
				return $dir . '/node';
			}
		}
		throw new \RuntimeException('node not found in PATH');
	}
}

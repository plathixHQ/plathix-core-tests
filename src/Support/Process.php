<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/** Running an external command: the only place where gates invoke processes. */
final class Process
{
	/**
	 * @param  list<string>          $command
	 * @param  array<string,string>  $env     addition to the environment
	 * @param  string|null           $stdin   text for standard input (otherwise input is empty)
	 * @return array{code:int,output:string} exit code and combined output (stdout, then stderr)
	 * @throws \RuntimeException the process did not start
	 */
	public static function run(array $command, ?string $cwd = null, array $env = [], ?string $stdin = null): array
	{
		$r = self::runSplit($command, $cwd, $env, $stdin);
		return [ 'code' => $r['code'], 'output' => $r['stdout'] . $r['stderr'] ];
	}

	/**
	 * Same as run(), but with separate streams: for programs where stdout is data and stderr is diagnostics.
	 *
	 * @param  list<string>          $command
	 * @param  array<string,string>  $env
	 * @param  array<string,string|false>|null $baseEnv replaces the inherited environment (null — inherit it)
	 * @return array{code:int,stdout:string,stderr:string}
	 * @throws \RuntimeException the process did not start
	 */
	public static function runSplit(array $command, ?string $cwd = null, array $env = [], ?string $stdin = null, ?array $baseEnv = null): array
	{
		$proc = proc_open(
			$command,
			[ 0 => $stdin === null ? [ 'file', '/dev/null', 'r' ] : [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ],
			$pipes,
			$cwd,
			$env === [] && null === $baseEnv ? null : array_merge($baseEnv ?? getenv(), $env)
		);
		if (! is_resource($proc)) {
			throw new \RuntimeException('did not start: ' . $command[0]);
		}
		if ($stdin !== null) {
			fwrite($pipes[0], $stdin);
			fclose($pipes[0]);
		}
		$out = (string) stream_get_contents($pipes[1]);
		$err = (string) stream_get_contents($pipes[2]);
		return [ 'code' => proc_close($proc), 'stdout' => $out, 'stderr' => $err ];
	}

	/**
	 * Runs git against the repository in $dir and nothing else: the repository variables of the outer process (`GIT_DIR`,
	 * `GIT_WORK_TREE`, `GIT_INDEX_FILE`…) are removed, because inside a commit hook they point at the repository being committed,
	 * and a `git init` or `git config` that inherited them would rewrite that repository instead of $dir. For throw-away
	 * repositories; a check of the repository the hook runs in uses `run()` and keeps the hook's environment.
	 *
	 * @param  list<string> $args arguments after `git -C <dir>`
	 * @return array{code:int,output:string}
	 */
	public static function isolatedGit(string $dir, array $args): array
	{
		$env = array_filter(getenv(), static fn ($name): bool => ! str_starts_with((string) $name, 'GIT_'), ARRAY_FILTER_USE_KEY);
		$r   = self::runSplit(array_merge([ 'git', '-C', $dir ], $args), null, [], null, $env);
		return [ 'code' => $r['code'], 'output' => $r['stdout'] . $r['stderr'] ];
	}
}

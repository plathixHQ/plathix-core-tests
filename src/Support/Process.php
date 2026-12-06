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
		$baseEnv ??= self::gitEnvironment($command, $cwd);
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
	 * The environment for a git command that works in a directory other than the repository the process itself runs in.
	 *
	 * Inside a commit hook `GIT_DIR` (and `GIT_INDEX_FILE`, `GIT_WORK_TREE`…) name the repository being committed and override the
	 * `-C <dir>` of the command: a `git init` or `git config` aimed at a throw-away directory would rewrite that repository instead
	 * (it becomes a bare one). So when the command names a directory (`-C <dir>`, or the target of `init`) outside the outer
	 * repository, the repository variables are dropped. A command aimed at the outer repository itself, or one that names no
	 * directory (it follows the working directory, as a hook check of the staged index does), keeps the environment.
	 *
	 * @param  list<string> $command
	 * @return array<string,string|false>|null the environment to use instead of the inherited one, null — inherit
	 */
	private static function gitEnvironment(array $command, ?string $cwd): ?array
	{
		if (($command[0] ?? '') !== 'git' || getenv('GIT_DIR') === false && getenv('GIT_INDEX_FILE') === false && getenv('GIT_WORK_TREE') === false) {
			return null;
		}
		$target = null;
		$i      = array_search('-C', $command, true);
		if (is_int($i) && isset($command[$i + 1])) {
			$target = $command[$i + 1];
		} elseif (($command[1] ?? '') === 'init' && count($command) > 2 && ! str_starts_with((string) end($command), '-')) {
			$target = (string) end($command);
		}
		if (null === $target) {
			return null;
		}
		$target = realpath($target) ?: $target;
		$outer  = self::outerRepositoryTop($cwd);
		if (null !== $outer && ($target === $outer || str_starts_with($target . '/', $outer . '/'))) {
			return null;
		}
		return array_filter(getenv(), static fn ($name): bool => ! str_starts_with((string) $name, 'GIT_'), ARRAY_FILTER_USE_KEY);
	}

	/** Top-level directory of the repository the process environment points at, null when it cannot be told. */
	private static function outerRepositoryTop(?string $cwd): ?string
	{
		$proc = proc_open([ 'git', 'rev-parse', '--show-toplevel' ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $cwd);
		if (! is_resource($proc)) {
			return null;
		}
		$out = trim((string) stream_get_contents($pipes[1]));
		stream_get_contents($pipes[2]);
		return proc_close($proc) === 0 && $out !== '' ? (realpath($out) ?: $out) : null;
	}
}

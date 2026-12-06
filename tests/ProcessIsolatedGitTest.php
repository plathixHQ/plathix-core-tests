<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Support\Process;

/**
 * `Process::isolatedGit()` acts on the repository it is given, never on the one the outer process points at (inside a commit
 * hook `GIT_DIR` names the repository being committed; a `git init` that inherited it would rewrite that repository).
 */
final class ProcessIsolatedGitTest extends TestCase
{
	public function testItIgnoresTheRepositoryVariablesOfTheOuterProcess(): void
	{
		$decoy = sys_get_temp_dir() . '/plx-outer-git-' . bin2hex(random_bytes(4));
		$dir   = sys_get_temp_dir() . '/plx-isolated-git-' . bin2hex(random_bytes(4));
		mkdir($dir, 0700, true);
		$saved = getenv('GIT_DIR');
		putenv('GIT_DIR=' . $decoy);
		try {
			self::assertSame(0, Process::isolatedGit($dir, [ 'init', '-q' ])['code']);
			self::assertSame(0, Process::isolatedGit($dir, [ 'config', 'user.email', 't@t' ])['code']);
		} finally {
			false === $saved ? putenv('GIT_DIR') : putenv('GIT_DIR=' . $saved);
		}
		self::assertFileDoesNotExist($decoy, 'the command followed GIT_DIR of the outer process');
		self::assertDirectoryExists($dir . '/.git', 'the repository was created where it was asked for');
		TempTree::remove($dir);
	}

	public function testTheOrdinaryRunnerKeepsTheEnvironmentForChecksOfTheHookRepository(): void
	{
		$r = Process::run([ 'sh', '-c', 'echo "$PLX_PROBE"' ], null, [ 'PLX_PROBE' => 'kept' ]);
		self::assertSame("kept\n", $r['output']);
	}
}

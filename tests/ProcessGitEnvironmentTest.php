<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Support\Process;

/**
 * `Process::run()` of a git command acts on the directory the command names, never on the one the outer process points at (inside a commit
 * hook `GIT_DIR` names the repository being committed; a `git init` that inherited it would rewrite that repository).
 */
final class ProcessGitEnvironmentTest extends TestCase
{
	public function testItIgnoresTheRepositoryVariablesOfTheOuterProcess(): void
	{
		$decoy = sys_get_temp_dir() . '/plx-outer-git-' . bin2hex(random_bytes(4));
		$dir   = sys_get_temp_dir() . '/plx-isolated-git-' . bin2hex(random_bytes(4));
		mkdir($dir, 0700, true);
		$saved = getenv('GIT_DIR');
		putenv('GIT_DIR=' . $decoy);
		try {
			self::assertSame(0, Process::run([ 'git', '-C', $dir, 'init', '-q' ])['code']);
			self::assertSame(0, Process::run([ 'git', '-C', $dir, 'config', 'user.email', 't@t' ])['code']);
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

	public function testAnOrdinaryGitCommandAimedAtAThrowAwayDirectoryIsIsolatedToo(): void
	{
		$decoy = sys_get_temp_dir() . '/plx-outer-git-' . bin2hex(random_bytes(4));
		$a     = sys_get_temp_dir() . '/plx-iso-a-' . bin2hex(random_bytes(4));
		$b     = sys_get_temp_dir() . '/plx-iso-b-' . bin2hex(random_bytes(4));
		mkdir($a, 0700, true);
		mkdir($b, 0700, true);
		$saved = getenv('GIT_DIR');
		putenv('GIT_DIR=' . $decoy);
		try {
			self::assertSame(0, Process::run([ 'git', '-C', $a, 'init', '-q' ])['code']);
			self::assertSame(0, Process::run([ 'git', 'init', '-q', $b ])['code']);
		} finally {
			false === $saved ? putenv('GIT_DIR') : putenv('GIT_DIR=' . $saved);
		}
		self::assertFileDoesNotExist($decoy, 'a plain git command followed GIT_DIR of the outer process');
		self::assertDirectoryExists($a . '/.git');
		self::assertDirectoryExists($b . '/.git');
		TempTree::remove($a);
		TempTree::remove($b);
	}

	public function testACommandAimedAtTheOuterRepositoryKeepsTheHookEnvironment(): void
	{
		$repo = sys_get_temp_dir() . '/plx-iso-outer-' . bin2hex(random_bytes(4));
		$git  = sys_get_temp_dir() . '/plx-iso-outer-git-' . bin2hex(random_bytes(4));
		mkdir($repo, 0700, true);
		self::assertSame(0, Process::run([ 'git', '-C', $repo, 'init', '-q', '--separate-git-dir=' . $git ])['code']);
		$saved = [ getenv('GIT_DIR'), getenv('GIT_WORK_TREE') ];
		putenv('GIT_DIR=' . $git);
		putenv('GIT_WORK_TREE=' . $repo);
		try {
			$r = Process::run([ 'git', '-C', $repo, 'rev-parse', '--git-dir' ], $repo);
		} finally {
			false === $saved[0] ? putenv('GIT_DIR') : putenv('GIT_DIR=' . $saved[0]);
			false === $saved[1] ? putenv('GIT_WORK_TREE') : putenv('GIT_WORK_TREE=' . $saved[1]);
		}
		self::assertSame(realpath($git), realpath(trim($r['output'])), 'a check of the repository the hook runs in sees the hook environment');
		TempTree::remove($repo);
		TempTree::remove($git);
	}
}

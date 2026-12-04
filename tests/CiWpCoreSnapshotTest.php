<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Support\Process;

/**
 * Shared WordPress core snapshot between runners. Instead of github.com, a local repository is used: a substitute `git` wrapper
 * rewrites the clone address `https://github.com/*.git` to `file://`; everything else is real git.
 */
final class CiWpCoreSnapshotTest extends TestCase
{
	private const REF = 'WordPress/WordPress#v1';

	private string $dir;

	private string $base;

	protected function setUp(): void
	{
		$this->dir  = sys_get_temp_dir() . '/plx-snap-' . bin2hex(random_bytes(4));
		$this->base = $this->dir . '/cache';
		$up         = $this->dir . '/upstream';
		mkdir($up, 0700, true);
		file_put_contents($up . '/wp-load.php', "<?php // core\n");
		foreach ([ [ 'init', '-q', '--initial-branch=main' ], [ '-c', 'user.email=t@t', '-c', 'user.name=t', 'add', 'wp-load.php' ], [ '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'core v1' ], [ 'tag', 'v1' ] ] as $git) {
			Process::run(array_merge([ 'git', '-C', $up ], $git));
		}
		mkdir($this->dir . '/shim');
		$real = trim(Process::run([ 'which', 'git' ])['output']);
		file_put_contents($this->dir . '/shim/git', "#!/bin/sh\nfor a in \"\$@\"; do case \"\$a\" in https://github.com/*.git) a=\"file://{$up}\";; esac; set -- \"\$@\" \"\$a\"; shift; done\nexec {$real} \"\$@\"\n");
		chmod($this->dir . '/shim/git', 0755);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/**
	 * @param list<string> $args
	 * @return array{0:int,1:string,2:string}
	 */
	private function snapshot(array $args, ?string $path = null): array
	{
		return CoreBin::run('ci-wp-core-snapshot', $args, [
			'CI_WP_CORE_SNAPSHOT_BASE_DIR' => $this->base,
			'PATH'                         => $path ?? $this->dir . '/shim:' . (string) getenv('PATH'),
		]);
	}

	public function testColdCacheClonesPublishesAndCopies(): void
	{
		[ $rc, $out ] = $this->snapshot([ '--ref', self::REF, '--dest', $this->dir . '/d1' ]);
		self::assertSame(0, $rc, $out);
		self::assertFileExists($this->dir . '/d1/wp-load.php');
		self::assertFileExists($this->base . '/WordPress-WordPress-v1/wp-load.php');
		self::assertSame([], glob($this->base . '/.building-*') ?: []);
	}

	public function testWarmCacheCopiesWithoutTouchingGit(): void
	{
		$this->snapshot([ '--ref', self::REF, '--dest', $this->dir . '/d1' ]);
		mkdir($this->dir . '/nogit');
		symlink((string) trim(Process::run([ 'which', 'node' ])['output']), $this->dir . '/nogit/node');
		[ $rc, $out ] = $this->snapshot([ '--ref', self::REF, '--dest', $this->dir . '/d2' ], $this->dir . '/nogit');
		self::assertSame(0, $rc, $out);
		self::assertStringContainsString('done (snapshot)', $out);
		self::assertFileExists($this->dir . '/d2/wp-load.php');
	}

	public function testRunnerThatLosesThePublishRaceUsesTheWinnersSnapshotAndLeavesNoOrphans(): void
	{
		$procs = [];
		foreach ([ 'a', 'b' ] as $name) {
			$procs[ $name ] = proc_open(
				[ CoreBin::node(), \Plathix\DevBin\Support\CoreBin::script('ci-wp-core-snapshot'), '--ref', self::REF, '--dest', $this->dir . '/' . $name ],
				[ 0 => [ 'file', '/dev/null', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ],
				$pipes,
				null,
				array_merge(getenv(), [ 'CI_WP_CORE_SNAPSHOT_BASE_DIR' => $this->base, 'PATH' => $this->dir . '/shim:' . (string) getenv('PATH') ])
			);
		}
		foreach ($procs as $proc) {
			self::assertIsResource($proc);
			self::assertSame(0, proc_close($proc));
		}
		self::assertFileExists($this->dir . '/a/wp-load.php');
		self::assertFileExists($this->dir . '/b/wp-load.php');
		self::assertFileExists($this->base . '/WordPress-WordPress-v1/wp-load.php');
		self::assertFileDoesNotExist($this->base . '/WordPress-WordPress-v1/WordPress-WordPress-v1', 'the second publisher does not place its build inside another snapshot');
		self::assertSame([], glob($this->base . '/.building-*') ?: []);
	}

	public function testCloneFailureIsReportedAndLeavesNoSnapshot(): void
	{
		[ $rc, , $err ] = $this->snapshot([ '--ref', 'No/SuchRepo', '--dest', $this->dir . '/d' ], '/usr/bin:/bin');
		self::assertSame(1, $rc);
		self::assertStringContainsString('git clone of', $err);
		self::assertDirectoryDoesNotExist($this->base . '/No-SuchRepo');
	}

	public function testBadArgumentsAreRefused(): void
	{
		self::assertSame(2, $this->snapshot([ '--ref', self::REF ])[0]);
		self::assertSame(2, $this->snapshot([ '--bogus', 'x' ])[0]);
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Support\Process;

/**
 * Preparation of stage from git-tracked files: exclusions, mirror, test files, module source assets.
 * The repository is a real git repository in a temporary directory.
 */
final class StageTreeTest extends TestCase
{
	private string $dir;

	private string $repo;

	protected function setUp(): void
	{
		$this->dir  = sys_get_temp_dir() . '/plx-stage-' . bin2hex(random_bytes(4));
		$this->repo = $this->dir . '/repo';
		mkdir($this->repo, 0700, true);
		Process::run([ 'git', '-C', $this->repo, 'init', '-q' ]);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/** @param array<string,string> $files */
	private function commit(array $files): void
	{
		foreach ($files as $rel => $text) {
			@mkdir(dirname($this->repo . '/' . $rel), 0700, true);
			file_put_contents($this->repo . '/' . $rel, $text);
		}
		Process::run([ 'git', '-C', $this->repo, 'add', '-A' ]);
	}

	/**
	 * @param list<string> $args
	 * @return array{0:int,1:string,2:string}
	 */
	private function stage(array $args = []): array
	{
		return CoreBin::run('stage-tree', array_merge([ $this->repo, $this->dir . '/stage' ], $args));
	}

	/** @return list<string> */
	private function staged(): array
	{
		$out = [];
		$it  = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir . '/stage', \FilesystemIterator::SKIP_DOTS));
		foreach ($it as $info) {
			$out[] = substr($info->getPathname(), strlen($this->dir . '/stage/'));
		}
		sort($out);
		return $out;
	}

	public function testOnlyTrackedFilesAreStagedUntrackedOnesAreNot(): void
	{
		$this->commit([ 'a.php' => '1', 'src/b.php' => '2' ]);
		file_put_contents($this->repo . '/stray.php', 'untracked');
		[ $rc ] = $this->stage();
		self::assertSame(0, $rc);
		self::assertSame([ 'a.php', 'src/b.php' ], $this->staged());
	}

	public function testExcludesMatchFirstComponentBasenameAndWholePath(): void
	{
		$this->commit([ 'docs/x.md' => '1', 'src/docs/keep.php' => '2', 'src/a.zip' => '3', 'Makefile' => '4', 'src/Modules/Old/legacy.php' => '5', 'src/ok.php' => '6' ]);
		[ $rc ] = $this->stage([ '--exclude=docs', '--exclude=*.zip', '--exclude=Makefile', '--exclude=src/Modules/Old/*' ]);
		self::assertSame(0, $rc);
		self::assertSame([ 'src/docs/keep.php', 'src/ok.php' ], $this->staged(), 'docs excluded only at the root; *.zip — by name in any directory');
	}

	public function testDeleteModeMirrorsAndPlainModeLeavesExtraFiles(): void
	{
		$this->commit([ 'a.php' => '1' ]);
		mkdir($this->dir . '/stage/old', 0700, true);
		file_put_contents($this->dir . '/stage/old/gone.php', 'x');
		$this->stage();
		self::assertContains('old/gone.php', $this->staged());
		$this->stage([ '--delete' ]);
		self::assertSame([ 'a.php' ], $this->staged());
		self::assertDirectoryDoesNotExist($this->dir . '/stage/old');
	}

	public function testExecutableBitAndSymlinkAreKept(): void
	{
		$this->commit([ 'run.sh' => '#!/bin/sh' ]);
		chmod($this->repo . '/run.sh', 0755);
		symlink('run.sh', $this->repo . '/link');
		Process::run([ 'git', '-C', $this->repo, 'add', '-A' ]);
		$this->stage();
		self::assertSame(0755, fileperms($this->dir . '/stage/run.sh') & 0777);
		self::assertTrue(is_link($this->dir . '/stage/link'));
		self::assertSame('run.sh', readlink($this->dir . '/stage/link'));
	}

	public function testStripTestsRemovesAllFourKindsAndEmptyTestDirectories(): void
	{
		$this->commit([ 'js/__tests__/a.js' => '1', 'js/__mocks__/m.js' => '2', 'js/a.test.js' => '3', 'js/b.spec.ts' => '4', 'js/real.js' => '5', '__tests__/top.js' => '6' ]);
		[ $rc ] = $this->stage([ '--strip-tests' ]);
		self::assertSame(0, $rc);
		self::assertSame([ 'js/real.js' ], $this->staged());
		self::assertDirectoryDoesNotExist($this->dir . '/stage/js/__tests__');
		self::assertDirectoryDoesNotExist($this->dir . '/stage/__tests__');
	}

	public function testStripSourceOnlyRemovesModuleAssetsAndTheEmptyAssetsDirectory(): void
	{
		$this->commit([ 'src/Modules/Folders/assets/ui.js' => '1', 'src/Modules/Folders/Service.php' => '2', 'assets/js/app.js' => '3' ]);
		self::assertSame(0, $this->stage([ '--strip-source-only' ])[0]);
		self::assertSame([ 'assets/js/app.js', 'src/Modules/Folders/Service.php' ], $this->staged());
		self::assertDirectoryDoesNotExist($this->dir . '/stage/src/Modules/Folders/assets');
	}

	public function testCustomSourceOnlyGlob(): void
	{
		$this->commit([ 'lib/raw/x.js' => '1', 'lib/keep.js' => '2' ]);
		self::assertSame(0, $this->stage([ '--strip-source-only=*/lib/raw/*' ])[0]);
		self::assertSame([ 'lib/keep.js' ], $this->staged());
	}

	public function testNoGitOrNoTrackedFilesStopsTheBuild(): void
	{
		[ $rc, , $err ] = $this->stage();
		self::assertSame(1, $rc, 'the repository has no tracked files');
		self::assertStringContainsString('BUILD BLOCKED: could not obtain the list of version-controlled files', $err);
		$plain = $this->dir . '/plain';
		mkdir($plain);
		[ $rc ] = CoreBin::run('stage-tree', [ $plain, $this->dir . '/stage2' ]);
		self::assertSame(1, $rc);
	}

	public function testBadArgumentsAreRefused(): void
	{
		self::assertSame(2, CoreBin::run('stage-tree', [ $this->repo ])[0]);
		self::assertSame(2, CoreBin::run('stage-tree', [ $this->repo, $this->dir . '/x', '--bogus' ])[0]);
	}
}

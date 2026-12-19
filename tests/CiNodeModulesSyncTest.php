<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Slice node_modules by the lock-file hash: if a slice exists, use hard links; otherwise fall back to pnpm. Instead of pnpm, use a stub,
 * while `cp -al` is real (shared inodes are checked).
 */
final class CiNodeModulesSyncTest extends TestCase
{
	private string $dir;

	private string $repo;

	protected function setUp(): void
	{
		$this->dir  = sys_get_temp_dir() . '/plx-nms-' . bin2hex(random_bytes(4));
		$this->repo = $this->dir . '/work/org/repo';
		mkdir($this->repo . '/bin', 0700, true);
		mkdir($this->dir . '/stub');
		file_put_contents($this->repo . '/pnpm-lock.yaml', "lockfileVersion: 9\n");
		file_put_contents($this->repo . '/main-plugin.php', "<?php\n/*\n * Plugin Name: T\n */\n");
		file_put_contents($this->repo . '/bin/product-profile.json', '{"version_constant":"X_VERSION","version_place":{"file":"x.php","template":"v{version}"},"readme_stable_tag":false,"ci_cache_leaf":"leaf"}');
		file_put_contents($this->dir . '/stub/pnpm', "#!/bin/sh\necho \"\$*\" >> \"\$CALLS\"\nmkdir -p node_modules && echo installed > node_modules/marker\nexit \${PNPM_RC:-0}\n");
		chmod($this->dir . '/stub/pnpm', 0755);
	}

	protected function tearDown(): void
	{
		@chmod($this->dir . '/slices', 0700);
		TempTree::remove($this->dir);
	}

	private function sha(): string
	{
		return hash('sha256', (string) file_get_contents($this->repo . '/pnpm-lock.yaml'));
	}

	private function makeSlice(string $base): void
	{
		mkdir($base . '/' . $this->sha() . '/pkg', 0700, true);
		file_put_contents($base . '/' . $this->sha() . '/pkg/index.js', 'slice');
	}

	/**
	 * @param array<string,string> $env
	 * @return array{0:int,1:string,2:string}
	 */
	private function sync(array $env = []): array
	{
		return CoreBin::run('ci-node-modules-sync', [], array_merge([
			'PATH'  => $this->dir . '/stub:' . (string) getenv('PATH'),
			'CALLS' => $this->dir . '/calls',
			'CI_NODE_MODULES_SLICE_DIR' => $this->dir . '/slices',
		], $env), $this->repo);
	}

	public function testMatchingSliceIsHardlinkedAndReplacesTheOldNodeModules(): void
	{
		$this->makeSlice($this->dir . '/slices');
		mkdir($this->repo . '/node_modules');
		file_put_contents($this->repo . '/node_modules/stale', 'old');
		[ $rc, $out ] = $this->sync();
		self::assertSame(0, $rc, $out);
		self::assertStringContainsString('done (slice)', $out);
		self::assertFileDoesNotExist($this->repo . '/node_modules/stale');
		self::assertSame(fileinode($this->dir . '/slices/' . $this->sha() . '/pkg/index.js'), fileinode($this->repo . '/node_modules/pkg/index.js'), 'hard link, not a copy');
		self::assertFileDoesNotExist($this->dir . '/calls', 'pnpm was not called');
	}

	public function testNoSliceFallsBackToFrozenPnpmInstall(): void
	{
		[ $rc, $out ] = $this->sync();
		self::assertSame(0, $rc, $out);
		self::assertStringContainsString('falling back to pnpm install', $out);
		self::assertSame("install --frozen-lockfile --network-concurrency=4\n", (string) file_get_contents($this->dir . '/calls'));
		self::assertFileExists($this->repo . '/node_modules/marker');
	}

	public function testFailedFallbackKeepsPnpmExitCode(): void
	{
		self::assertSame(5, $this->sync([ 'PNPM_RC' => '5' ])[0]);
	}

	public function testSliceForAnotherLockfileHashIsNotUsed(): void
	{
		mkdir($this->dir . '/slices/' . str_repeat('0', 64), 0700, true);
		self::assertStringContainsString('falling back', $this->sync()[1]);
	}

	public function testMissingLockfileIsRefused(): void
	{
		unlink($this->repo . '/pnpm-lock.yaml');
		[ $rc, , $err ] = $this->sync();
		self::assertSame(2, $rc);
		self::assertStringContainsString('pnpm-lock.yaml not found', $err);
	}

	public function testAlternativeLockfileFromEnvironment(): void
	{
		file_put_contents($this->repo . '/other.lock', 'x');
		unlink($this->repo . '/pnpm-lock.yaml');
		self::assertSame(0, $this->sync([ 'CI_NODE_MODULES_LOCKFILE' => 'other.lock' ])[0]);
	}

	public function testUnreadableSliceBaseIsAHostMisconfigurationNotAMissingSlice(): void
	{
		mkdir($this->dir . '/slices', 0700);
		chmod($this->dir . '/slices', 0000);
		if (is_readable($this->dir . '/slices')) {
			self::markTestSkipped('permissions do not restrict this user');
		}
		[ $rc, , $err ] = $this->sync();
		self::assertSame(2, $rc);
		self::assertStringContainsString('not readable on this runner', $err);
	}

	public function testInCiTheBaseDirComesFromTheWorkspaceAndTheProfileLeaf(): void
	{
		$base = $this->dir . '/work/.ci-cache/node-modules-slice-leaf';
		$this->makeSlice($base);
		[ $rc, $out ] = CoreBin::run('ci-node-modules-sync', [], [
			'PATH' => $this->dir . '/stub:' . (string) getenv('PATH'), 'CALLS' => $this->dir . '/calls',
			'GITHUB_WORKSPACE' => $this->repo, 'CI_NODE_MODULES_SLICE_DIR' => '',
		], $this->repo);
		self::assertSame(0, $rc, $out);
		self::assertStringContainsString('done (slice)', $out);
	}

	public function testWithoutCiAndWithoutExplicitDirItRefusesToGuessAHostPath(): void
	{
		// Explicitly outside CI: on the GitHub runner, the variable is set by the environment itself.
		[ $rc, , $err ] = $this->sync([ 'CI_NODE_MODULES_SLICE_DIR' => '', 'GITHUB_WORKSPACE' => '' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('CI_NODE_MODULES_SLICE_DIR is not set', $err);
	}

	public function testInCiWithoutProfileLeafIsRefused(): void
	{
		file_put_contents($this->repo . '/bin/product-profile.json', '{"version_constant":"X_VERSION","version_place":{"file":"x.php","template":"v{version}"},"readme_stable_tag":false}');
		[ $rc, , $err ] = CoreBin::run('ci-node-modules-sync', [], [ 'GITHUB_WORKSPACE' => $this->repo, 'CI_NODE_MODULES_SLICE_DIR' => '' ], $this->repo);
		self::assertSame(2, $rc);
		self::assertStringContainsString('no ci_cache_leaf', $err);
	}
}

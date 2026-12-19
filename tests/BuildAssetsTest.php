<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Asset build: skip when `assets/` is not older than `resources/`; step order (dependencies, profile checks,
 * output cleanup, webpack, copying CSS not included in the build). `pnpm` and `wp-scripts` are stubs that write a call log.
 */
final class BuildAssetsTest extends TestCase
{
	private string $dir;

	private string $repo;

	protected function setUp(): void
	{
		$this->dir  = sys_get_temp_dir() . '/plx-assets-' . bin2hex(random_bytes(4));
		$this->repo = $this->dir . '/repo';
		foreach ([ 'resources/js', 'resources/css', 'assets/js', 'assets/css', 'bin', 'stub' ] as $d) {
			mkdir(($d === 'stub' ? $this->dir : $this->repo) . '/' . $d, 0700, true);
		}
		file_put_contents($this->repo . '/main-plugin.php', "<?php\n/*\n * Plugin Name: T\n */\n");
		$this->profile([]);
		foreach ([ 'pnpm', 'wp-scripts', 'gate' ] as $tool) {
			file_put_contents($this->dir . '/stub/' . $tool, "#!/bin/sh\necho \"{$tool} \$*\" >> \"\$CALLS\"\n[ \"\$FAIL_TOOL\" = \"{$tool}\" ] && exit 9\n" . ( $tool === 'wp-scripts' ? "echo built > assets/js/app.js; echo built > assets/css/built.css\n" : '' ) . "exit 0\n");
			chmod($this->dir . '/stub/' . $tool, 0755);
		}
		file_put_contents($this->repo . '/resources/js/app.js', "import '../css/used.css';\nconst a = './x/imported.css';\n");
		file_put_contents($this->repo . '/resources/css/orphan.css', 'orphan');
		file_put_contents($this->repo . '/resources/css/imported.css', 'imported');
		file_put_contents($this->repo . '/resources/css/built.css', 'source');
		file_put_contents($this->repo . '/assets/old.js', 'stale');
		file_put_contents($this->repo . '/assets/old-rtl.css', 'stale');
		file_put_contents($this->repo . '/assets/keep.txt', 'keep');
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/** @param list<list<string>> $checks */
	private function profile(array $checks): void
	{
		file_put_contents($this->repo . '/bin/product-profile.json', (string) json_encode([ 'version_constant' => 'X_VERSION', 'version_place' => [ 'file' => 'x.php', 'template' => "'{version}'" ], 'readme_stable_tag' => false, 'pre_build_checks' => $checks ]));
	}

	/**
	 * @param array<string,string> $env
	 * @return array{0:int,1:string,2:string}
	 */
	private function build(array $env = []): array
	{
		return CoreBin::run('build-assets', [ $this->repo ], array_merge([ 'PATH' => $this->dir . '/stub:' . (string) getenv('PATH'), 'CALLS' => $this->dir . '/calls' ], $env), $this->repo);
	}

	/** @return list<string> */
	private function calls(): array
	{
		return is_file($this->dir . '/calls') ? array_values(array_filter(explode("\n", (string) file_get_contents($this->dir . '/calls')))) : [];
	}

	private function age(string $rel, int $secondsAgo): void
	{
		touch($this->repo . '/' . $rel, time() - $secondsAgo);
	}

	public function testBuildsInOrderAndCopiesOnlyCssThatNeitherWebpackNorJsProvides(): void
	{
		$this->profile([ [ $this->dir . '/stub/gate', 'one' ] ]);
		[ $rc, $out ] = $this->build();
		self::assertSame(0, $rc, $out);
		self::assertSame([ 'pnpm install --frozen-lockfile', 'gate one', 'wp-scripts build' ], $this->calls());
		self::assertFileDoesNotExist($this->repo . '/assets/old.js');
		self::assertFileDoesNotExist($this->repo . '/assets/old-rtl.css');
		self::assertFileExists($this->repo . '/assets/keep.txt', 'files of other types are not touched');
		self::assertFileExists($this->repo . '/assets/css/orphan.css', 'unconnected CSS is copied');
		self::assertFileDoesNotExist($this->repo . '/assets/css/imported.css', 'CSS imported from JS is not copied');
		self::assertSame('built', trim((string) file_get_contents($this->repo . '/assets/css/built.css')), 'already-built CSS is not overwritten');
	}

	public function testSkipsWhenAssetsAreNotOlderThanSources(): void
	{
		$this->age('resources/js/app.js', 100);
		$this->age('resources/css/orphan.css', 100);
		$this->age('resources/css/imported.css', 100);
		$this->age('resources/css/built.css', 100);
		file_put_contents($this->repo . '/assets/js/app.js', 'built');
		$this->age('assets/js/app.js', 10);
		[ $rc, $out ] = $this->build();
		self::assertSame(0, $rc);
		self::assertStringContainsString('no rebuild needed', $out);
		self::assertSame([], $this->calls());
	}

	public function testForceBuildIgnoresFreshness(): void
	{
		$this->age('resources/js/app.js', 100);
		file_put_contents($this->repo . '/assets/js/app.js', 'built');
		$this->age('assets/js/app.js', 10);
		self::assertContains('wp-scripts build', ( $this->build([ 'PLX_ASSETS_FORCE_BUILD' => '1' ]) )[0] === 0 ? $this->calls() : []);
	}

	public function testSourceNewerThanAssetsTriggersBuild(): void
	{
		file_put_contents($this->repo . '/assets/js/app.js', 'built');
		$this->age('assets/js/app.js', 100);
		self::assertSame(0, $this->build()[0]);
		self::assertContains('wp-scripts build', $this->calls());
	}

	public function testSymlinkedNodeModulesSkipsInstall(): void
	{
		mkdir($this->dir . '/shared');
		symlink($this->dir . '/shared', $this->repo . '/node_modules');
		$this->build();
		self::assertSame([ 'wp-scripts build' ], $this->calls());
	}

	public function testFailedCheckStopsBeforeAnythingIsDeleted(): void
	{
		$this->profile([ [ $this->dir . '/stub/gate' ] ]);
		[ $rc ] = $this->build([ 'FAIL_TOOL' => 'gate' ]);
		self::assertSame(9, $rc);
		self::assertSame([ 'pnpm install --frozen-lockfile', 'gate ' ], $this->calls());
		self::assertFileExists($this->repo . '/assets/old.js', 'output is not cleaned until checks pass');
	}

	public function testFailedInstallAndFailedWebpackKeepTheirCodes(): void
	{
		self::assertSame(9, $this->build([ 'FAIL_TOOL' => 'pnpm' ])[0]);
		@unlink($this->dir . '/calls');
		self::assertSame(9, $this->build([ 'FAIL_TOOL' => 'wp-scripts' ])[0]);
	}

	public function testMissingProfileIsRefused(): void
	{
		unlink($this->repo . '/bin/product-profile.json');
		self::assertSame(2, $this->build()[0]);
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * `ci-node-modules-slice`: the host-side builder of the shared node_modules slice. Neither a real pnpm nor the network is needed: `pnpm` is a stub
 * executable first in PATH. Axes: a slice is built and swapped in atomically; a current slice is not rebuilt; a failed pnpm and SIGTERM in the
 * middle of the install leave no `.building-*`; no lockfile, no slice directory or bad arguments; in cron a broken pair does not block the others.
 */
final class CiNodeModulesSliceTest extends TestCase
{
	private const PNPM = <<<'SH'
#!/usr/bin/env bash
echo "$PWD $*" >> "$PNPM_LOG"
[[ -n "${PNPM_SLEEP:-}" ]] && exec sleep "$PNPM_SLEEP"
[[ "${PNPM_FAIL:-}" == "$(basename "$(dirname "$PWD")")" || "${PNPM_FAIL:-}" == all ]] && exit 7
mkdir node_modules && echo built > node_modules/marker
SH;

	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-slice-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/stub', 0700, true);
		file_put_contents($this->dir . '/stub/pnpm', self::PNPM . "\n");
		chmod($this->dir . '/stub/pnpm', 0755);
		file_put_contents($this->dir . '/pnpm.log', '');
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/** @return array<string,string> */
	private function env(string $slices = ''): array
	{
		return [
			'PATH'     => $this->dir . '/stub:' . (string) getenv('PATH'),
			'PNPM_LOG' => $this->dir . '/pnpm.log',
			'CI_NODE_MODULES_SLICE_DIR'  => $slices,
			'CI_NODE_MODULES_LOCKFILE'   => '',
		];
	}

	private function repo(string $name = 'repo', string $lock = "lock-v1\n"): string
	{
		$path = $this->dir . '/' . $name;
		mkdir($path);
		file_put_contents($path . '/pnpm-lock.yaml', $lock);
		file_put_contents($path . '/package.json', '{}');
		file_put_contents($path . '/pnpm-workspace.yaml', "packages: []\n");

		return $path;
	}

	/**
	 * @param list<string>         $args
	 * @param array<string,string> $extra
	 * @return array{0:int,1:string}
	 */
	private function slice(array $args, string $slices = '', array $extra = []): array
	{
		[ $rc, $out, $err ] = CoreBin::run('ci-node-modules-slice', $args, array_merge($this->env($slices), $extra));

		return [ $rc, $out . $err ];
	}

	private function calls(): int
	{
		return count(array_filter(explode("\n", (string) file_get_contents($this->dir . '/pnpm.log'))));
	}

	/** @return list<string> */
	private function entries(string $dir): array
	{
		return is_dir($dir) ? array_values(array_diff(scandir($dir) ?: [], [ '.', '..' ])) : [];
	}

	public function testBuildSwapsInTheSliceAtomically(): void
	{
		$base = $this->dir . '/slices';
		[ $rc, $out ] = $this->slice([ 'build', $this->repo() ], $base);
		self::assertSame(0, $rc, $out);
		$digest = hash('sha256', "lock-v1\n");
		self::assertSame('built', trim((string) file_get_contents($base . '/' . $digest . '/marker')));
		self::assertSame([ $digest ], $this->entries($base), 'the transient directory is left behind');
		self::assertStringContainsString('--frozen-lockfile --network-concurrency=4', (string) file_get_contents($this->dir . '/pnpm.log'));
		self::assertStringContainsString('built and swapped in', $out);
	}

	public function testInputsAreCopiedIntoTheBuildDirectory(): void
	{
		file_put_contents($this->dir . '/stub/pnpm', "#!/usr/bin/env bash\nls >> \"\$PNPM_LOG\"\nmkdir node_modules\n");
		$this->slice([ 'build', $this->repo() ], $this->dir . '/slices');
		$files = preg_split('/\s+/', trim((string) file_get_contents($this->dir . '/pnpm.log'))) ?: [];
		sort($files);
		self::assertSame([ 'package.json', 'pnpm-lock.yaml', 'pnpm-workspace.yaml' ], $files);
	}

	public function testUpToDateSliceIsNotRebuilt(): void
	{
		$repo = $this->repo();
		$this->slice([ 'build', $repo ], $this->dir . '/slices');
		[ $rc, $out ] = $this->slice([ 'build', $repo ], $this->dir . '/slices');
		self::assertSame(0, $rc, $out);
		self::assertStringContainsString('already exists, nothing to do', $out);
		self::assertSame(1, $this->calls());
	}

	public function testChangedLockfileGetsANewSliceAndTheOldOneStays(): void
	{
		$repo = $this->repo();
		$this->slice([ 'build', $repo ], $this->dir . '/slices');
		file_put_contents($repo . '/pnpm-lock.yaml', "lock-v2\n");
		$this->slice([ 'build', $repo ], $this->dir . '/slices');
		self::assertCount(2, $this->entries($this->dir . '/slices'));
	}

	public function testFailedPnpmLeavesNoTransientDirectory(): void
	{
		[ $rc, $out ] = $this->slice([ 'build', $this->repo() ], $this->dir . '/slices', [ 'PNPM_FAIL' => 'all' ]);
		self::assertSame(1, $rc, $out);
		self::assertSame([], $this->entries($this->dir . '/slices'), 'a failed build left traces the reader could see');
	}

	public function testSigtermInTheMiddleOfTheInstallCleansTheTransientDirectory(): void
	{
		$base = $this->dir . '/slices';
		$proc = proc_open(
			[ CoreBin::node(), \Plathix\DevBin\Support\CoreBin::script('ci-node-modules-slice'), 'build', $this->repo() ],
			[ 0 => [ 'file', '/dev/null', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ],
			$pipes,
			null,
			array_merge((array) getenv(), $this->env($base), [ 'PNPM_SLEEP' => '30' ])
		);
		self::assertIsResource($proc);
		for ($i = 0; $i < 200 && ! ($this->calls() > 0 && $this->transient($base)); $i++) {
			usleep(50000);
		}
		self::assertTrue($this->transient($base), 'the build did not start');
		proc_terminate($proc, 15);
		for ($i = 0; $i < 200 && (proc_get_status($proc)['running']); $i++) {
			usleep(50000);
		}
		self::assertFalse(proc_get_status($proc)['running'], 'the process did not stop on SIGTERM');
		proc_close($proc);
		self::assertSame([], $this->entries($base), 'SIGTERM left a transient directory');
	}

	private function transient(string $base): bool
	{
		foreach ($this->entries($base) as $name) {
			if (str_starts_with($name, '.building-')) {
				return true;
			}
		}

		return false;
	}

	public function testMissingLockfileIsRefused(): void
	{
		mkdir($this->dir . '/empty');
		[ $rc, $out ] = $this->slice([ 'build', $this->dir . '/empty' ], $this->dir . '/slices');
		self::assertSame(2, $rc, $out);
		self::assertStringContainsString('not found', $out);
	}

	/** @return array<string,array{0:list<string>}> */
	public static function badUsage(): array
	{
		return [ 'no arguments' => [ [] ], 'build without a path' => [ [ 'build' ] ], 'build with two paths' => [ [ 'build', 'a', 'b' ] ], 'unknown command' => [ [ 'wild' ] ], 'cron without pairs' => [ [ 'cron' ] ] ];
	}

	/**
	 * @param list<string> $args
	 * @dataProvider badUsage
	 */
	public function testBadUsageExitsWithTwo(array $args): void
	{
		self::assertSame(2, $this->slice($args)[0]);
	}

	public function testCustomLockfileName(): void
	{
		$repo = $this->repo();
		file_put_contents($repo . '/other.lock', "x\n");
		[ $rc, $out ] = $this->slice([ 'build', $repo ], $this->dir . '/slices', [ 'CI_NODE_MODULES_LOCKFILE' => 'other.lock' ]);
		self::assertSame(0, $rc, $out);
		self::assertDirectoryExists($this->dir . '/slices/' . hash('sha256', "x\n"));
	}

	public function testMissingSliceDirectoryIsRefusedInsteadOfGuessed(): void
	{
		[ $rc, $out ] = $this->slice([ 'build', $this->repo() ]);
		self::assertSame(2, $rc, $out);
		self::assertStringContainsString('no slice directory', $out);
	}

	public function testCronBuildsAllPairsAndSurvivesABrokenOne(): void
	{
		$a = $this->repo('a', "A\n");
		$b = $this->repo('b', "B\n");
		[ $rc, $out ] = $this->slice([ 'cron', $a . ':' . $this->dir . '/sa', 'malformed-no-colon', $b . ':' . $this->dir . '/sb' ]);
		self::assertSame(1, $rc, $out);
		self::assertStringContainsString("malformed pair 'malformed-no-colon'", $out);
		self::assertStringContainsString('1 pair(s) failed: malformed-no-colon', $out);
		self::assertDirectoryExists($this->dir . '/sa/' . hash('sha256', "A\n"));
		self::assertDirectoryExists($this->dir . '/sb/' . hash('sha256', "B\n"), 'a broken pair blocked its neighbour');
	}

	public function testCronFailedBuildIsReportedAndOthersContinue(): void
	{
		$a = $this->repo('a', "A\n");
		$b = $this->repo('b', "B\n");
		[ $rc, $out ] = $this->slice([ 'cron', $a . ':' . $this->dir . '/sa', $b . ':' . $this->dir . '/sb' ], '', [ 'PNPM_FAIL' => 'sa' ]);
		self::assertSame(1, $rc, $out);
		self::assertStringContainsString('FAILED for', $out);
		self::assertDirectoryExists($this->dir . '/sb/' . hash('sha256', "B\n"));
	}

	public function testCronAllOk(): void
	{
		[ $rc, $out ] = $this->slice([ 'cron', $this->repo('a', "A\n") . ':' . $this->dir . '/sa' ]);
		self::assertSame(0, $rc, $out);
		self::assertStringContainsString('all pairs OK', $out);
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * `ci-stand-gc`: retention and cleanup of a self-hosted CI runner host. A live Docker never takes part: `docker` is a fake executable on the
 * process boundary (first in PATH), its state is a JSON file and every call is appended to a calls file. The script runs as a real child process.
 */
final class CiStandGcTest extends TestCase
{
	private const FAKE_DOCKER = <<<'PHP'
#!%s
<?php
$args  = array_slice($argv, 1);
$state = is_file((string) getenv('FAKE_DOCKER')) ? json_decode((string) file_get_contents((string) getenv('FAKE_DOCKER')), true) : [];
file_put_contents(getenv('FAKE_DOCKER') . '.calls', json_encode($args) . "\n", FILE_APPEND);
$out = static function (array $lines): void {
	foreach ($lines as $line) {
		echo $line, "\n";
	}
};
$has = static fn (string $needle): bool => in_array($needle, $args, true);
if (($args[0] ?? '') === 'ps' && $has('status=exited')) {
	$out($state['exited'] ?? []);
} elseif (($args[0] ?? '') === 'ps' && $has('status=running')) {
	$out($state['running'] ?? []);
} elseif (($args[0] ?? '') === 'ps' && ($args[1] ?? '') === '-a') {
	$out($state['container_images'] ?? []);
} elseif (($args[0] ?? '') === 'images' && $has('dangling=true')) {
	$out($state['dangling'] ?? []);
} elseif (($args[0] ?? '') === 'images') {
	$out($state['images'] ?? []);
} elseif (($args[0] ?? '') === 'inspect') {
	$name = end($args);
	if (isset($state['inspect'][$name])) {
		echo $state['inspect'][$name], "\n";
	} else {
		exit(1);
	}
} elseif (($args[0] ?? '') === 'image' && ($args[1] ?? '') === 'inspect') {
	echo $state['image_ids'][end($args)] ?? '', "\n";
}
PHP;

	private const IMAGES = [
		'wp-env-plathix-abc12345-wordpress 111111111111',
		'wp-env-plathix-def67890-wordpress 222222222222',
		'wp-env-otherproject-11111111-wordpress 333333333333',
		'wp-env-plathix-release-abc12345-wordpress 444444444444',
		'wp-env-plathix-pro-release-d32ab27b-wordpress 555555555555',
	];

	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-gc-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/stub', 0700, true);
		file_put_contents($this->dir . '/stub/docker', sprintf(self::FAKE_DOCKER, PHP_BINARY) . "\n");
		chmod($this->dir . '/stub/docker', 0755);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/** @param array<string,mixed> $state */
	private function dockerState(array $state): void
	{
		file_put_contents($this->dir . '/docker.json', (string) json_encode($state));
	}

	/** @return list<list<string>> */
	private function calls(string ...$prefix): array
	{
		$file = $this->dir . '/docker.json.calls';
		$all  = is_file($file) ? array_map(static fn (string $l): array => array_values(array_map('strval', (array) json_decode($l, true))), array_filter(explode("\n", (string) file_get_contents($file)))) : [];

		return array_values(array_filter($all, static fn (array $call): bool => array_slice($call, 0, count($prefix)) === $prefix));
	}

	/** @return list<string> the second argument of every call that starts with the given prefix */
	private function second(string ...$prefix): array
	{
		return array_map(static fn (array $call): string => (string) ($call[1] ?? ''), $this->calls(...$prefix));
	}

	/**
	 * Runs the script with every directory pointing at a missing path unless overridden.
	 *
	 * @param array<string,string> $env
	 * @param list<string>         $args
	 * @return array{0:int,1:string,2:string}
	 */
	private function gc(array $env = [], array $args = [], string $slug = 'plathix'): array
	{
		return CoreBin::run('ci-stand-gc', $args, array_merge([
			'PLUGIN_SLUG_FOR_GC'          => $slug,
			'BUILDS_DIR'                  => $this->dir . '/builds',
			'RUNNER_HOME'                 => $this->dir . '/home',
			'WP_ENV_RUNS_DIR'             => $this->dir . '/runs',
			'CI_WP_CORE_SNAPSHOT_BASE_DIR' => $this->dir . '/snaps',
			'DOCKER_SOCKET'               => $this->dir . '/no-socket',
			'PATH'                        => $this->dir . '/stub:' . (string) getenv('PATH'),
			'FAKE_DOCKER'                 => $this->dir . '/docker.json',
		], $env));
	}

	private function age(string $path, int $seconds): void
	{
		touch($path, time() - $seconds);
	}

	private static function stamp(int $secondsAgo): string
	{
		return gmdate('Y-m-d\TH:i:s', time() - $secondsAgo) . '.000000000Z';
	}

	// ── discovery of runner work directories ────────────────────────────────────────────────

	public function testAutodetectFindsEveryRunnerWorkDirectory(): void
	{
		foreach ([ 'actions-runner-plathix', 'actions-runner-plathix-2', 'other' ] as $name) {
			mkdir($this->dir . '/home/' . $name . '/_work', 0700, true);
		}
		$old = $this->dir . '/home/actions-runner-plathix-2/_work/a1b2c3d4-e5f6-7890-abcd-ef0123456789';
		mkdir($old);
		$this->age($old, 7200);
		$ignored = $this->dir . '/home/other/_work/a1b2c3d4-e5f6-7890-abcd-ef0123456780';
		mkdir($ignored);
		$this->age($ignored, 7200);
		self::assertSame(0, $this->gc()[0]);
		self::assertDirectoryDoesNotExist($old);
		self::assertDirectoryExists($ignored, 'only actions-runner-* directories are runner roots');
	}

	public function testExplicitWorkspaceRootKeepsASingleDirectory(): void
	{
		mkdir($this->dir . '/home/actions-runner-x/_work', 0700, true);
		$untouched = $this->dir . '/home/actions-runner-x/_work/a1b2c3d4-e5f6-7890-abcd-ef0123456789';
		mkdir($untouched);
		$this->age($untouched, 7200);
		mkdir($this->dir . '/ws');
		$this->gc([ 'WORKSPACE_ROOT' => $this->dir . '/ws' ]);
		self::assertDirectoryExists($untouched);
	}

	// ── workspace leftovers and diagnostic logs ─────────────────────────────────────────────

	public function testOldUuidArtifactIsRemovedAndFreshOrNamedOnesAreKept(): void
	{
		$ws    = $this->dir . '/ws';
		$old   = $ws . '/a1b2c3d4-e5f6-7890-abcd-ef0123456789';
		$fresh = $ws . '/11111111-2222-3333-4444-555555555555';
		$named = $ws . '/plathix';
		$tar   = $old . '.tar.gz';
		foreach ([ $old, $fresh, $named ] as $path) {
			mkdir($path, 0700, true);
		}
		file_put_contents($tar, 'x');
		foreach ([ $old, $named, $tar ] as $path) {
			$this->age($path, 7200);
		}
		$this->gc([ 'WORKSPACE_ROOT' => $ws ]);
		self::assertDirectoryDoesNotExist($old);
		self::assertFileDoesNotExist($tar, 'the paired .tar.gz goes too');
		self::assertDirectoryExists($fresh);
		self::assertDirectoryExists($named, 'a meaningful name does not match the UUID anchor');
	}

	public function testWorkspaceScanDepthIsLimitedToFour(): void
	{
		$ws      = $this->dir . '/ws';
		$deep    = $ws . '/a/b/c/d/a1b2c3d4-e5f6-7890-abcd-ef0123456789';
		$shallow = $ws . '/a/b/c/a1b2c3d4-e5f6-7890-abcd-ef0123456780';
		mkdir($deep, 0700, true);
		mkdir($shallow, 0700, true);
		$this->age($deep, 7200);
		$this->age($shallow, 7200);
		$this->gc([ 'WORKSPACE_ROOT' => $ws ]);
		self::assertDirectoryExists($deep, 'depth 5 is not scanned');
		self::assertDirectoryDoesNotExist($shallow);
	}

	public function testOldDiagLogIsRemovedAndFreshOneIsKept(): void
	{
		$diag = $this->dir . '/p4/_diag';
		mkdir($diag, 0700, true);
		mkdir($this->dir . '/p4/_work');
		file_put_contents($diag . '/old-run.log', 'x');
		file_put_contents($diag . '/new-run.log', 'x');
		$this->age($diag . '/old-run.log', 10 * 86400);
		$this->gc([ 'WORKSPACE_ROOT' => $this->dir . '/p4/_work', 'DIAG_RETENTION_DAYS' => '7' ]);
		self::assertFileDoesNotExist($diag . '/old-run.log');
		self::assertFileExists($diag . '/new-run.log');
	}

	// ── builds/ ─────────────────────────────────────────────────────────────────────────────

	public function testKeepsTheNewestZipsAndTheAliases(): void
	{
		mkdir($this->dir . '/builds');
		for ($i = 0; $i < 5; $i++) {
			file_put_contents($this->dir . "/builds/plugin-$i.zip", 'x');
			$this->age($this->dir . "/builds/plugin-$i.zip", (10 - $i) * 100);
		}
		file_put_contents($this->dir . '/builds/latest-release.zip', 'x');
		$this->age($this->dir . '/builds/latest-release.zip', 99999);
		$this->gc([ 'KEEP_N' => '2' ]);
		$left = array_values(array_diff((array) scandir($this->dir . '/builds'), [ '.', '..' ]));
		sort($left);
		self::assertSame([ 'latest-release.zip', 'plugin-3.zip', 'plugin-4.zip' ], $left);
	}

	public function testProAliasesAreSlugSpecific(): void
	{
		mkdir($this->dir . '/builds');
		foreach ([ 'plathix-pro-latest.zip', 'plathix-pro-latest-test.zip', 'old-1.zip', 'old-2.zip' ] as $i => $name) {
			file_put_contents($this->dir . '/builds/' . $name, 'x');
			$this->age($this->dir . '/builds/' . $name, 1000 + $i);
		}
		$this->gc([ 'KEEP_N' => '1' ], [], 'plathix-pro');
		self::assertFileExists($this->dir . '/builds/plathix-pro-latest.zip');
		self::assertFileExists($this->dir . '/builds/plathix-pro-latest-test.zip');
		self::assertFileExists($this->dir . '/builds/old-1.zip', 'the newest non-alias file is kept');
		self::assertFileDoesNotExist($this->dir . '/builds/old-2.zip');
	}

	// ── docker: containers and images ───────────────────────────────────────────────────────

	public function testTaggedImageWithoutContainerIsRemovedAndForeignOrBusyOnesAreKept(): void
	{
		$this->dockerState([
			'images'           => self::IMAGES,
			'container_images' => [ 'wp-env-plathix-def67890-wordpress-1' ],
			'image_ids'        => [ 'wp-env-plathix-def67890-wordpress-1' => 'sha256:222222222222000000000000000000000000000000000000000000000000' ],
		]);
		$this->gc();
		$ids = $this->second('rmi');
		self::assertContains('111111111111', $ids, 'an image without a container is removed');
		self::assertNotContains('222222222222', $ids, 'an image with a container is kept');
		self::assertNotContains('333333333333', $ids, 'a foreign slug does not match the anchor');
		self::assertContains('444444444444', $ids, 'a release-lane image without a container is removed');
		self::assertNotContains('555555555555', $ids, 'a PRO release image does not match the Free anchor');
	}

	public function testProPassDoesNotTouchFreeImages(): void
	{
		$this->dockerState([ 'images' => array_merge(self::IMAGES, [ 'wp-env-plathix-pro-abc12345-wordpress 666666666666' ]) ]);
		$this->gc([], [], 'plathix-pro');
		$ids = $this->second('rmi');
		sort($ids);
		self::assertSame([ '555555555555', '666666666666' ], $ids);
	}

	public function testStoppedContainersUseTheAnchor(): void
	{
		$this->dockerState([ 'exited' => [ 'wp-env-plathix-abc12345-tests-wordpress-1', 'wp-env-plathix-pro-abc12345-wordpress-1', 'registry' ] ]);
		$this->gc();
		self::assertSame([ 'wp-env-plathix-abc12345-tests-wordpress-1' ], $this->second('rm'));
	}

	public function testDanglingImagesAreRemovedOnlyWhenWpEnvOrUntagged(): void
	{
		$this->dockerState([ 'dangling' => [ 'aaa <none>', 'bbb wp-env-plathix-abc12345-wordpress', 'ccc someone/else' ] ]);
		$this->gc();
		$ids = $this->second('rmi');
		sort($ids);
		self::assertSame([ 'aaa', 'bbb' ], $ids);
		self::assertNotSame([], $this->calls('image', 'prune', '-f'));
		self::assertNotSame([], $this->calls('image', 'prune', '-af', '--filter', 'until=168h'));
	}

	public function testOnlyTheStructuralSignatureOfABuildOrphanMatches(): void
	{
		$old   = self::stamp(3 * 3600);
		$fresh = self::stamp(60);
		$this->dockerState([
			'exited'  => [ 'orphan-old', 'orphan-fresh', 'ci-image-step', 'job-actions', 'wpenv-service', 'registry-like', 'entrypoint-set' ],
			'inspect' => [
				'orphan-old'     => '/bin/sh|0|1|' . $old,
				'orphan-fresh'   => '/bin/sh|0|1|' . $fresh,
				'ci-image-step'  => '/bin/sh|0|0|' . $old,
				'job-actions'    => 'tail|0|1|' . $old,
				'wpenv-service'  => 'docker-entrypoint.sh|0|1|' . $old,
				'registry-like'  => '/entrypoint.sh|0|1|' . $old,
				'entrypoint-set' => '/bin/sh|1|1|' . $old,
			],
		]);
		$this->gc();
		self::assertSame([ 'orphan-old' ], $this->second('rm'));
	}

	/** @return array<string,array{0:string}> */
	public static function nearMissSignatures(): array
	{
		return [
			'two mounts'     => [ '/bin/sh|0|2|' ],
			'another shell'  => [ '/bin/ash|0|1|' ],
			'entrypoint set' => [ '/bin/sh|2|1|' ],
		];
	}

	/** @dataProvider nearMissSignatures */
	public function testEachPartOfTheOrphanPredicateIsLoadBearing(string $signature): void
	{
		$this->dockerState([ 'exited' => [ 'x' ], 'inspect' => [ 'x' => $signature . self::stamp(7200) ] ]);
		$this->gc();
		self::assertSame([], $this->calls('rm'));
	}

	public function testUnparseableFinishedAtIsSkipped(): void
	{
		$this->dockerState([ 'exited' => [ 'x' ], 'inspect' => [ 'x' => '/bin/sh|0|1|not-a-time' ] ]);
		$this->gc();
		self::assertSame([], $this->calls('rm'));
	}

	public function testOnlyAnchoredContainersOlderThanTheThresholdAreStopped(): void
	{
		$created = static fn (int $hours): string => gmdate('Y-m-d H:i:s', time() - $hours * 3600) . ' +0000 UTC';
		$this->dockerState([ 'running' => [
			"wp-env-plathix-abc12345-wordpress-1\t" . $created(7),
			"wp-env-plathix-abc12345-cli-1\t" . $created(1),
			"wp-env-plathix-pro-abc12345-wordpress-1\t" . $created(9),
			"registry\t" . $created(99),
		] ]);
		$this->gc();
		self::assertSame([ [ 'stop', '--time=30', 'wp-env-plathix-abc12345-wordpress-1' ] ], $this->calls('stop'));
		self::assertSame([ [ 'rm', '-f', 'wp-env-plathix-abc12345-wordpress-1' ] ], $this->calls('rm', '-f'));
	}

	// ── run header, arguments, exit codes ───────────────────────────────────────────────────

	public function testRevisionMatchesTheMd5OfTheScriptAndTheRunCompletes(): void
	{
		[ $rc, $out ] = $this->gc([ 'PATH' => $this->dir . '/empty-path' ]);
		self::assertSame(0, $rc, $out);
		$file = dirname(\Plathix\DevBin\Support\CoreBin::script('ci-stand-gc')) . '/../src/ci-stand-gc.js';
		self::assertStringContainsString('rev=' . substr(md5((string) file_get_contents($file)), 0, 12), $out);
		self::assertStringContainsString('gc run complete', $out);
		self::assertStringContainsString('docker not found, skip docker gc', $out);
	}

	public function testEveryLineIsTimestamped(): void
	{
		[ , $out ] = $this->gc();
		$lines = array_filter(explode("\n", $out));
		self::assertNotSame([], $lines);
		foreach ($lines as $line) {
			self::assertMatchesRegularExpression('/^\[\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\] \[ci-stand-gc\] /', $line);
		}
	}

	public function testSlugIsMandatory(): void
	{
		[ $rc, , $err ] = CoreBin::run('ci-stand-gc', [], [ 'PLUGIN_SLUG_FOR_GC' => '' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('PLUGIN_SLUG_FOR_GC must be set', $err);
	}

	public function testDryRunArgumentEnablesTheGuard(): void
	{
		mkdir($this->dir . '/runs/old', 0700, true);
		$this->age($this->dir . '/runs/old', 10 * 3600);
		[ $rc, $out ] = $this->gc([], [ '--dry-run' ]);
		self::assertSame(0, $rc);
		self::assertDirectoryExists($this->dir . '/runs/old');
		self::assertStringContainsString('DRY_RUN=1', $out);
	}

	// ── BuildKit cache through the daemon API ───────────────────────────────────────────────

	/**
	 * Runs the script against a fake daemon on a unix socket (a separate node process records the request line).
	 *
	 * @param array<string,string> $env
	 */
	private function cacheRequest(array $env = []): string
	{
		$sock = $this->dir . '/d.sock';
		$seen = $this->dir . '/seen.txt';
		$code = "require('http').createServer((q,r)=>{require('fs').writeFileSync(process.argv[2],q.method+' '+q.url);r.end('{}');setTimeout(()=>process.exit(0),50);}).listen(process.argv[1]);";
		$proc = proc_open([ CoreBin::node(), '-e', $code, $sock, $seen ], [ 0 => [ 'file', '/dev/null', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ], $pipes);
		self::assertIsResource($proc);
		for ($i = 0; $i < 100 && ! file_exists($sock); $i++) {
			usleep(50000);
		}
		$this->gc(array_merge([ 'DOCKER_SOCKET' => $sock ], $env));
		proc_close($proc);

		return is_file($seen) ? (string) file_get_contents($seen) : '';
	}

	public function testBuildCachePruneIsAPostWithAllAndTheThreshold(): void
	{
		$request = $this->cacheRequest([ 'BUILDER_CACHE_PRUNE_HOURS' => '24' ]);
		self::assertStringStartsWith('POST /build/prune?', $request);
		self::assertStringContainsString('all=1', $request);
		self::assertStringContainsString('until%22%3A%5B%2224h%22%5D', $request);
	}

	public function testBuildCacheDefaultThresholdIsTwoHours(): void
	{
		self::assertStringContainsString('until%22%3A%5B%222h%22%5D', $this->cacheRequest());
	}

	public function testMissingDockerSocketIsNotAnError(): void
	{
		[ $rc, $out ] = $this->gc();
		self::assertSame(0, $rc);
		self::assertStringContainsString('skip build cache prune', $out);
	}

	// ── per-run wp-env cache directories ────────────────────────────────────────────────────

	/** @return array{0:string,1:string,2:string,3:string} stale, fresh, nested old, outside */
	private function makeRuns(): array
	{
		$runs   = $this->dir . '/runs';
		$stale  = $runs . '/111-1';
		$fresh  = $runs . '/222-1';
		$nested = $fresh . '/inner-old';
		$out    = $this->dir . '/outside-old';
		mkdir($nested, 0700, true);
		mkdir($stale);
		mkdir($out);
		foreach ([ $stale, $nested, $out ] as $path) {
			$this->age($path, 10 * 3600);
		}

		return [ $stale, $fresh, $nested, $out ];
	}

	public function testStaleRunDirIsRemovedAndFreshOrNeighbouringOnesAreKept(): void
	{
		[ $stale, $fresh, $nested, $out ] = $this->makeRuns();
		$this->gc([ 'STALE_UP_HOURS' => '6' ]);
		self::assertDirectoryDoesNotExist($stale);
		self::assertDirectoryExists($fresh, 'a running run is untouched');
		self::assertDirectoryExists($nested, 'not deeper into a live run');
		self::assertDirectoryExists($out, 'not outside its own directory');
	}

	public function testMissingRunsDirIsNotAnError(): void
	{
		[ $rc, $out ] = $this->gc();
		self::assertSame(0, $rc);
		self::assertStringContainsString('skip per-run wp-env cache gc', $out);
	}

	public function testDryRunKeepsTheStaleRunDirAndSaysSo(): void
	{
		[ $stale ] = $this->makeRuns();
		[ , $out ] = $this->gc([ 'DRY_RUN' => '1' ]);
		self::assertDirectoryExists($stale);
		self::assertStringContainsString('[dry-run] would run', $out);
	}

	public function testWithoutDryRunTheStaleRunDirIsDeleted(): void
	{
		[ $stale ] = $this->makeRuns();
		$this->gc();
		self::assertDirectoryDoesNotExist($stale);
	}

	public function testOnlyTheExactValueOneEnablesTheDryRunGuard(): void
	{
		[ $stale ] = $this->makeRuns();
		$this->gc([ 'DRY_RUN' => 'yes' ]);
		self::assertDirectoryDoesNotExist($stale, 'DRY_RUN=yes is not "1" and does not protect');
	}

	public function testNoMutatingDockerCallIsMadeInDryRun(): void
	{
		$this->dockerState([
			'exited'  => [ 'wp-env-plathix-abc12345-wordpress-1', 'orphan' ],
			'inspect' => [ 'orphan' => '/bin/sh|0|1|' . self::stamp(3 * 3600) ],
			'running' => [ "wp-env-plathix-abc12345-cli-1\t" . gmdate('Y-m-d H:i:s', time() - 9 * 3600) . ' +0000 UTC' ],
			'dangling' => [ 'aaa <none>' ],
			'images'  => [ 'wp-env-plathix-abc12345-wordpress 111111111111' ],
		]);
		[ $rc, $out ] = $this->gc([ 'DRY_RUN' => '1' ]);
		self::assertSame(0, $rc, $out);
		foreach ($this->calls() as $call) {
			self::assertNotContains($call[0], [ 'rm', 'rmi', 'stop' ], implode(' ', $call));
			self::assertNotSame([ 'image', 'prune' ], array_slice($call, 0, 2), implode(' ', $call));
		}
		self::assertStringContainsString('[dry-run] would run: docker rm', $out);
	}

	// ── shared git-core snapshots ───────────────────────────────────────────────────────────

	/** @return array{0:string,1:string,2:string} known, unknown, building */
	private function makeSnaps(): array
	{
		$snaps = $this->dir . '/snaps';
		$paths = [ $snaps . '/WordPress-WordPress-7.1', $snaps . '/WordPress-WordPress-6.0', $snaps . '/.building-WordPress-WordPress-7.1-123' ];
		foreach ($paths as $path) {
			mkdir($path, 0700, true);
			$this->age($path, 30 * 86400);
		}

		return $paths;
	}

	public function testKnownSnapshotLivesUnknownGoesAndBuildingIsUntouched(): void
	{
		[ $known, $unknown, $building ] = $this->makeSnaps();
		$this->gc([ 'WP_CORE_SNAPSHOT_KNOWN_REFS' => 'WordPress-WordPress-7.1' ]);
		self::assertDirectoryExists($known, 'a known snapshot lives regardless of mtime');
		self::assertDirectoryDoesNotExist($unknown);
		self::assertDirectoryExists($building);
	}

	public function testWithoutAKnownListNothingIsDeleted(): void
	{
		[ , $unknown ] = $this->makeSnaps();
		[ , $out ]     = $this->gc();
		self::assertDirectoryExists($unknown, 'fail-closed');
		self::assertStringContainsString('fail-closed', $out);
	}

	public function testMissingSnapshotBaseIsNotAnError(): void
	{
		[ $rc, $out ] = $this->gc();
		self::assertSame(0, $rc);
		self::assertStringContainsString('skip wp-core-snapshot gc', $out);
	}

	public function testDryRunKeepsUnknownSnapshots(): void
	{
		[ , $unknown ] = $this->makeSnaps();
		$this->gc([ 'DRY_RUN' => '1', 'WP_CORE_SNAPSHOT_KNOWN_REFS' => 'WordPress-WordPress-7.1' ]);
		self::assertDirectoryExists($unknown);
	}

	// ── docker timestamps ───────────────────────────────────────────────────────────────────

	public function testDockerTimestampFormatsParseToTheSameInstant(): void
	{
		$script = dirname(\Plathix\DevBin\Support\CoreBin::script('ci-stand-gc')) . '/../src/ci-stand-gc.js';
		$js     = "const {parseTime:p}=require(process.argv[1]);console.log(JSON.stringify(['2026-08-27 17:52:46 +0000 UTC','2026-08-27T17:52:46Z','2026-11-06T10:11:12.123456789Z','2026-11-06T10:11:12Z','yesterday'].map(p)));";
		$out = (string) shell_exec(escapeshellarg(CoreBin::node()) . ' -e ' . escapeshellarg($js) . ' ' . escapeshellarg((string) realpath($script)));
		/** @var list<float|null> $t */
		$t = json_decode($out, true);
		self::assertSame($t[0], $t[1], 'the " UTC" suffix and the offset form are the same instant');
		self::assertSame(1787853166.0, $t[0] + 0.0);
		self::assertEqualsWithDelta(1793959872.123, $t[2], 0.001, 'nanoseconds are cut to milliseconds');
		self::assertSame(1793959872.0, $t[3] + 0.0);
		self::assertNull($t[4]);
	}
}

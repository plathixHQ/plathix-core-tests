<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Support\Process;

/**
 * ZIP build pipeline by product profiles: steps, name and alias, profile checks, delivery. The repository is a real git
 * repository, `zip` and `unzip` are real, and the comment stripper is real.
 */
final class BuildZipTest extends TestCase
{
	private PluginTree $tree;
	/** Own temp directory of the test: the build's stage directories go here, so other processes using the shared temp directory cannot disturb the comparisons. */
	private string $tmp;

	protected function setUp(): void
	{
		$this->tmp = sys_get_temp_dir() . '/plx-bz-tmp-' . bin2hex(random_bytes(4));
		mkdir($this->tmp);
		$this->tree = new PluginTree('plathix');
		$this->tree->put('plathix.php', "<?php\n/**\n * Plugin Name: T\n * Version:           1.0.0\n */\n// internal note\n");
		$this->tree->put('includes/bootstrap.php', "<?php\ndefine('PLATHIX_VERSION', '1.0.0');\n");
		$this->tree->put('readme.txt', "=== T ===\nStable tag: 1.0.0\n");
		$this->tree->put('src/A.php', "<?php\n// strip me\nfinal class A {}\n");
		$this->tree->put('src/PhpstanRules/R.php', '<?php // dev only');
		$this->tree->put('tests/ATest.php', '<?php // test');
		$this->tree->put('docs/x.md', 'doc');
		$this->tree->put('composer.json', '{}');
		// The product's development-tools installation: the fixture's own tools/dev/vendor.
		$this->tree->put('tests/dev-tools.php', "<?php\nreturn dirname(__DIR__) . '/tools/dev/vendor';\n");
		$this->profiles([ 'steps' => [ 'stage', 'strip-comments', 'purge-roles', 'stamp-version', 'normalize-permissions' ] ]);
		Process::run([ 'git', '-C', $this->tree->root, 'init', '-q' ]);
		Process::run([ 'git', '-C', $this->tree->root, 'add', 'plathix.php', 'includes', 'readme.txt', 'src', 'tests', 'docs', 'composer.json', 'uninstall.php' ]);
		Process::run([ 'git', '-C', $this->tree->root, '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'init' ]);
	}

	protected function tearDown(): void
	{
		$this->tree->remove();
		TempTree::remove($this->tmp);
	}

	/** @param array<string,mixed> $build */
	private function profiles(array $build): void
	{
		$this->tree->put('bin/build-profile.json', (string) json_encode($build + [
			'top_dir'      => 'plathix',
			'stage_prefix' => 'plx-buildzip-test',
			'name'         => 'plathix-{build_version}{test_suffix}.zip',
			'latest'       => 'builds/latest-{kind}.zip',
			'excludes'     => [ '.git', 'tests', 'docs', 'bin', 'builds', 'vendor', '*.zip' ],
			'verify'       => [],
		]));
		$this->tree->put('bin/zip-profile.json', (string) json_encode([ 'dev_only_dirs' => [ 'src/PhpstanRules' ], 'build_only_paths' => [ 'composer.json' ] ]));
	}

	/** @return array{0:int,1:string,2:string} */
	private function build(string ...$args): array
	{
		return CoreBin::run('build-zip', array_values(array_merge([ $this->tree->root ], $args)), [ 'TMPDIR' => $this->tmp ]);
	}

	/** @return array<string,string> */
	private function entries(string $zipPath): array
	{
		$zip = new \ZipArchive();
		$zip->open($zipPath);
		$out = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = (string) $zip->getNameIndex($i);
			if (! str_ends_with($name, '/')) {
				$out[ $name ] = (string) $zip->getFromIndex($i);
			}
		}
		$zip->close();
		ksort($out);
		return $out;
	}

	/** @return array<string,string> */
	private function report(string $stdout): array
	{
		$r = [];
		foreach (explode("\n", trim($stdout)) as $line) {
			if (str_contains($line, '=')) {
				[ $k, $v ] = explode('=', $line, 2);
				$r[ $k ] = $v;
			}
		}
		return $r;
	}

	/** The JS lexer comes from the product's tool installation; a product that declares none is refused, by name. */
	public function testAProductWithoutDevToolsInstallationIsRefusedAtCommentStrip(): void
	{
		Process::run([ 'git', '-C', $this->tree->root, 'rm', '-q', 'tests/dev-tools.php' ]);
		Process::run([ 'git', '-C', $this->tree->root, '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'no tools' ]);
		[ $rc, , $err ] = $this->build();
		self::assertNotSame(0, $rc);
		self::assertStringContainsString('comment strip: no ', $err);
		self::assertStringContainsString('declares no development-tools installation', $err);
	}

	public function testTestBuildProducesAVersionedZipWithoutDevAndBuildOnlyFiles(): void
	{
		$before = glob($this->tmp . '/plx-buildzip-test.*') ?: [];
		[ $rc, $out, $err ] = $this->build();
		self::assertSame(0, $rc, $err);
		$r = $this->report($out);
		self::assertMatchesRegularExpression('~/builds/plathix-1\.0\.0\.\d{14}-test\.zip$~', $r['OUT']);
		self::assertSame($r['OUT'] !== '' ? hash_file('sha256', $r['OUT']) : '', $r['SHA256']);
		self::assertSame(hash_file('sha256', $r['OUT']), hash_file('sha256', $r['LATEST']));
		self::assertStringEndsWith('/builds/latest-test.zip', $r['LATEST']);
		$entries = $this->entries($r['OUT']);
		self::assertSame([ 'plathix/includes/bootstrap.php', 'plathix/plathix.php', 'plathix/readme.txt', 'plathix/src/A.php', 'plathix/uninstall.php' ], array_keys($entries));
		self::assertSame("<?php\nfinal class A {}\n", $entries['plathix/src/A.php']);
		self::assertStringContainsString("'PLATHIX_VERSION', '1.0.0'", $entries['plathix/includes/bootstrap.php']);
		self::assertSame($before, glob($this->tmp . '/plx-buildzip-test.*') ?: [], 'stage removed after successful build');
	}

	public function testReleaseNameHasNoTestSuffix(): void
	{
		[ $rc, $out ] = $this->build('release');
		self::assertSame(0, $rc);
		$r = $this->report($out);
		self::assertMatchesRegularExpression('~/builds/plathix-1\.0\.0\.\d{14}\.zip$~', $r['OUT']);
		self::assertStringEndsWith('/builds/latest-release.zip', $r['LATEST']);
	}

	public function testAFailingGateStopsDeliveryAndKeepsTheStageForInspection(): void
	{
		mkdir($this->tree->root . '/tools/dev/vendor/bin', 0700, true);
		file_put_contents($this->tree->root . '/tools/dev/vendor/bin/verify-fail', "#!/bin/sh\necho \"gate saw \$1\" >&2\nexit 1\n");
		chmod($this->tree->root . '/tools/dev/vendor/bin/verify-fail', 0755);
		$this->profiles([ 'steps' => [ 'stage' ], 'verify' => [ [ 'verify-fail', '{zip}' ] ] ]);
		[ $rc, $out, $err ] = $this->build();
		self::assertSame(1, $rc);
		self::assertStringContainsString('the verification verify-fail failed', $err);
		self::assertStringContainsString('gate saw', $err);
		self::assertMatchesRegularExpression('~^STAGE=' . preg_quote($this->tmp, '~') . '/plx-buildzip-test\.~m', $out);
		self::assertSame([], glob($this->tree->root . '/builds/*.zip') ?: [], 'nothing was delivered');
		foreach (glob($this->tmp . '/plx-buildzip-test.*') ?: [] as $left) {
			TempTree::remove($left);
		}
	}

	public function testAMissingGateCommandIsAFailureNotASkip(): void
	{
		$this->profiles([ 'steps' => [ 'stage' ], 'verify' => [ [ 'verify-nowhere', '{zip}' ] ] ]);
		[ $rc, , $err ] = $this->build();
		self::assertSame(1, $rc);
		self::assertStringContainsString('is not installed', $err);
		foreach (glob($this->tmp . '/plx-buildzip-test.*') ?: [] as $left) {
			TempTree::remove($left);
		}
	}

	public function testUnknownStepAndAnEmptyStageStopTheBuild(): void
	{
		$this->profiles([ 'steps' => [ 'no-such-step' ] ]);
		self::assertStringContainsString('unknown build step: no-such-step', $this->build()[2]);
		$this->profiles([ 'steps' => [] ]);
		[ $rc, , $err ] = $this->build();
		self::assertSame(1, $rc);
		self::assertStringContainsString('stage dir is missing or empty', $err);
		foreach (glob($this->tmp . '/plx-buildzip-test.*') ?: [] as $left) {
			TempTree::remove($left);
		}
	}

	public function testAnAliasThatIsADirectoryIsRefusedBeforeAnythingIsDelivered(): void
	{
		mkdir($this->tree->root . '/builds/latest-test.zip', 0700, true);
		[ $rc, , $err ] = $this->build();
		self::assertSame(1, $rc);
		self::assertStringContainsString('is a directory — the alias cannot be published over it', $err);
		self::assertSame([], glob($this->tree->root . '/builds/plathix-*.zip') ?: []);
		foreach (glob($this->tmp . '/plx-buildzip-test.*') ?: [] as $left) {
			TempTree::remove($left);
		}
	}

	public function testBadArgumentsAndMissingProfileAreRefused(): void
	{
		$codes   = [];
		$codes[] = CoreBin::run('build-zip', [])[0];
		$codes[] = CoreBin::run('build-zip', [ $this->tree->root, 'staging' ])[0];
		unlink($this->tree->root . '/bin/build-profile.json');
		$codes[] = $this->build()[0];
		self::assertSame([ 2, 2, 1 ], $codes);
	}

	/**
	 * Holds the tree lock for `$seconds` and returns the process only once the lock is really taken: the holder writes its
	 * line from inside `flock`, so the line on disk is the signal. A fixed pause instead would race a loaded machine.
	 */
	private function holdLock(int $seconds): mixed
	{
		$file = $this->tree->root . '/.build.lock';
		$proc = proc_open([ 'flock', $file, 'sh', '-c', "echo '4242 test-holder' > '{$file}'; sleep {$seconds}" ], [ 0 => [ 'file', '/dev/null', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ], $pipes);
		self::assertIsResource($proc);
		$deadline = microtime(true) + 10;
		while (trim((string) @file_get_contents($file)) !== '4242 test-holder') {
			self::assertTrue(proc_get_status($proc)['running'], 'TEST BROKEN: the lock holder exited before taking the lock');
			self::assertLessThan($deadline, microtime(true), 'TEST BROKEN: the lock holder did not take the lock within 10s');
			usleep(10000);
		}
		return $proc;
	}

	public function testABuildWaitsForAnotherBuildOfTheSameTreeAndThenRuns(): void
	{
		$proc = $this->holdLock(2);
		[ $rc, $out, $err ] = $this->build();
		proc_close($proc);
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('a build is already running in this tree (4242 test-holder); waiting up to 900s...', $err);
		self::assertStringContainsString('OUT=', $out);
	}

	public function testALockThatIsNotReleasedInTimeCancelsTheBuildWithoutAnArtifact(): void
	{
		$this->profiles([ 'steps' => [ 'stage' ], 'lock_timeout_sec' => 1 ]);
		$proc = $this->holdLock(4);
		[ $rc, , $err ] = $this->build();
		proc_terminate($proc);
		proc_close($proc);
		self::assertSame(1, $rc);
		self::assertStringContainsString('was not released within 1s (held by 4242 test-holder) — build cancelled.', $err);
		self::assertSame([], glob($this->tree->root . '/builds/*.zip') ?: []);
	}

	public function testWithoutFlockTheBuildIsRefusedFailClosed(): void
	{
		$nop = sys_get_temp_dir() . '/plx-noflock-' . bin2hex(random_bytes(4));
		mkdir($nop);
		symlink((string) trim((string) shell_exec('command -v node')), $nop . '/node');
		[ $rc, , $err ] = CoreBin::run('build-zip', [ $this->tree->root ], [ 'PATH' => $nop, 'TMPDIR' => $this->tmp ]);
		TempTree::remove($nop);
		self::assertSame(1, $rc);
		self::assertStringContainsString('flock not found — the build lock cannot be taken, build cancelled (fail-closed)', $err);
	}

	public function testReportCarriesTheHumanReadableSize(): void
	{
		[ , $out ] = $this->build();
		self::assertStringNotContainsString('version bumped', $out, 'step output is not included in the report');
		self::assertMatchesRegularExpression('~^SIZE=\d+([.,]\d)?[KM]?$~m', $out);
	}

	public function testStaleStagesOlderThanADayAreRemovedAndFreshOnesKept(): void
	{
		$old   = $this->tmp . '/plx-buildzip-test.stale' . bin2hex(random_bytes(3));
		$fresh = $this->tmp . '/plx-buildzip-test.fresh' . bin2hex(random_bytes(3));
		mkdir($old);
		mkdir($fresh);
		touch($old, time() - 3 * 86400);
		[ $rc ] = $this->build();
		$oldGone    = ! is_dir($old);
		$freshStays = is_dir($fresh);
		TempTree::remove($old);
		TempTree::remove($fresh);
		self::assertSame(0, $rc);
		self::assertTrue($oldGone, 'old residue was removed');
		self::assertTrue($freshStays, 'fresh directory (another ongoing build) was left untouched');
	}

	public function testGeneratedAssetsAreCopiedAndStrippedAndEmptyAssetsStopTheBuild(): void
	{
		mkdir($this->tree->root . '/assets/css', 0700, true);
		mkdir($this->tree->root . '/assets/js', 0700, true);
		file_put_contents($this->tree->root . '/assets/css/app.css', "/* internal note */\na { color: red; }\n");
		file_put_contents($this->tree->root . '/assets/js/app.js.map', 'x');
		file_put_contents($this->tree->root . '/assets/js/app.asset.php', "<?php\n// generated\nreturn array();\n");
		$this->profiles([ 'steps' => [ 'stage', [ 'step' => 'generated-assets', 'strip_comments' => true ] ] ]);
		[ $rc, $out, $err ] = $this->build();
		self::assertSame(0, $rc, $err);
		$r = $this->report($out);
		$entries = $this->entries($r['OUT']);
		self::assertSame("a { color: red; }\n", $entries['plathix/assets/css/app.css'], 'comments in generated assets were stripped');
		self::assertSame("<?php\nreturn array();\n", $entries['plathix/assets/js/app.asset.php']);
		TempTree::remove($this->tree->root . '/assets/js');
		mkdir($this->tree->root . '/assets/js', 0700);
		sleep(1);
		[ $rc, , $err ] = $this->build();
		self::assertSame(1, $rc);
		self::assertStringContainsString('is missing or empty — run build-assets first.', $err);
		foreach (glob($this->tmp . '/plx-buildzip-test.*') ?: [] as $left) {
			TempTree::remove($left);
		}
	}

	public function testBuildsOfDifferentTreesRunAtTheSameTimeWithoutTouchingEachOthersStage(): void
	{
		$other = new PluginTree('plathix');
		foreach ([ 'plathix.php', 'includes/bootstrap.php', 'readme.txt', 'src/A.php', 'composer.json', 'tests/dev-tools.php', 'bin/build-profile.json', 'bin/zip-profile.json', 'bin/product-profile.json' ] as $rel) {
			@mkdir(dirname($other->root . '/' . $rel), 0777, true);
			copy($this->tree->root . '/' . $rel, $other->root . '/' . $rel);
		}
		file_put_contents($other->root . '/src/A.php', "<?php\nfinal class OtherTree {}\n");
		Process::run([ 'git', '-C', $other->root, 'init', '-q' ]);
		Process::run([ 'git', '-C', $other->root, 'add', 'plathix.php', 'includes', 'readme.txt', 'src', 'composer.json' ]);
		Process::run([ 'git', '-C', $other->root, '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'x' ]);
		$procs = [];
		$logs  = [];
		foreach ([ 'one' => $this->tree->root, 'two' => $other->root ] as $name => $root) {
			$logs[ $name ]  = sys_get_temp_dir() . '/plx-par-' . bin2hex(random_bytes(3)) . '.out';
			$procs[ $name ] = proc_open(
				[ CoreBin::node(), \Plathix\DevBin\Support\CoreBin::script('build-zip'), $root ],
				[ 0 => [ 'file', '/dev/null', 'r' ], 1 => [ 'file', $logs[ $name ], 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ],
				$pipes,
				null,
				array_merge(getenv(), [ 'TMPDIR' => $this->tmp ])
			);
		}
		foreach ($procs as $proc) {
			self::assertIsResource($proc);
			self::assertSame(0, proc_close($proc));
		}
		$zips = [];
		foreach ($logs as $name => $log) {
			preg_match('/^OUT=(.+)$/m', (string) file_get_contents($log), $m);
			$zips[ $name ] = $this->entries($m[1] ?? '');
			unlink($log);
		}
		$other->remove();
		self::assertStringContainsString('final class A', $zips['one']['plathix/src/A.php']);
		self::assertStringContainsString('final class OtherTree', $zips['two']['plathix/src/A.php']);
	}
}

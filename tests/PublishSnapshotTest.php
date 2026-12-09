<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Support\Process;

/**
 * Snapshot for the public mirror (`core-bin publish-snapshot stage`). The sample repository is under git, and the publication
 * profile is test data. Composition, refusals, and edit ordering are checked: `sweep:keep` markers are removed before “as-is”
 * tests, while tests are published as written.
 */
final class PublishSnapshotTest extends TestCase
{
	private string $base;
	private string $repo;

	protected function setUp(): void
	{
		$this->base = sys_get_temp_dir() . '/plx-pubsnap-' . bin2hex(random_bytes(4));
		$this->repo = $this->base . '/repo';
		$this->put('main.php', "<?php\n\$x = 1;\n");
		$this->put('src/A.php', "<?php\n\$pattern = 'MARK'; # sweep:keep\n# sweep:keep\n\$y = 2;\n");
		$this->put('src/__tests__/a.test.js', "it('keeps # sweep:keep', () => {}); # sweep:keep\n");
		$this->put('src/Dev/Rule.php', "<?php\n");
		$this->put('tests/T.php', "<?php // as written\n");
		$this->put('tests/stand/S.php', "<?php // private stand\n");
		$this->put('notes/x.md', "never\n");
		$this->put('package.json', "{\"scripts\":{\"lint\":\"node bin/lint.js\",\"deploy\":\"bash bin/deploy.sh\"}}\n");
		$this->put('bin/lint.js', "require('./lib/helper.js');\n// lib/commented-only.js\n");
		$this->put('bin/lib/helper.js', "module.exports = 1;\n");
		$this->put('bin/lib/commented-only.js', "x\n");
		$this->put('bin/deploy.sh', "echo private\n");
		$this->put('bin/data.json', "{}\n");
		$this->put('PUBLIC-README.md', "public readme\n");
		$this->git('init', '-q');
		$this->git('add', '-A');
		$this->git('-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-q', '-m', 'init');
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->base);
	}

	private function put(string $rel, string $text): void
	{
		$path = $this->repo . '/' . $rel;
		if (! is_dir(dirname($path))) {
			mkdir(dirname($path), 0700, true);
		}
		file_put_contents($path, $text);
	}

	private function git(string ...$args): void
	{
		$r = Process::run([ 'git', '-C', $this->repo, ...array_values($args) ]);
		self::assertSame(0, $r['code'], $r['output']);
	}

	/** @param array<string,mixed> $override */
	private function profile(array $override = []): string
	{
		$file = $this->base . '/profile.json';
		file_put_contents($file, (string) json_encode(array_merge([
			'snapshot_paths' => [ 'main.php', 'src', 'tests', 'package.json' ],
			'never'          => [ 'notes' => 'private notes', 'bin' => 'assembled separately', 'PUBLIC-README.md' => 'generated' ],
			'exclude_paths'  => [ 'tests/stand' ],
			'as_is_globs'    => [ '*/__tests__/*', '*.test.*' ],
			'as_is_roots'    => [ 'src' ],
			'bin_roots'      => [ 'data.json' ],
			'bin_never'      => [ 'deploy.sh' ],
			'generated'      => [ 'README.md' => 'PUBLIC-README.md' ],
			'purge'          => [ 'src/Dev' ],
		], $override)));
		return $file;
	}

	/** @return array{0:int,1:string,2:string} */
	private function stage(?string $profile = null): array
	{
		return CoreBin::run('publish-snapshot', [ 'stage', $this->repo, $this->base . '/stage', '--profile=' . ( $profile ?? $this->profile() ), '--allowlist=' . $this->base . '/allow' ]);
	}

	private function staged(string $rel): string
	{
		return (string) file_get_contents($this->base . '/stage/' . $rel);
	}

	public function testTheSnapshotCarriesTheCompositionAndNothingElse(): void
	{
		[ $rc, $out, $err ] = $this->stage();
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('STAGE=' . $this->base . '/stage', $out);
		self::assertFileExists($this->base . '/stage/main.php');
		self::assertFileDoesNotExist($this->base . '/stage/notes/x.md', 'never');
		self::assertFileDoesNotExist($this->base . '/stage/tests/stand/S.php', 'exclude_paths');
		self::assertFileDoesNotExist($this->base . '/stage/src/Dev/Rule.php', 'purge');
		self::assertSame("public readme\n", $this->staged('README.md'), 'generated');
	}

	public function testBinCarriesItsRootsTheManifestNamesAndTheirClosureOnly(): void
	{
		self::assertSame(0, $this->stage()[0]);
		self::assertFileExists($this->base . '/stage/bin/data.json', 'data root');
		self::assertFileExists($this->base . '/stage/bin/lint.js', 'named by package.json');
		self::assertFileExists($this->base . '/stage/bin/lib/helper.js', 'loaded by a shipped script');
		self::assertFileDoesNotExist($this->base . '/stage/bin/lib/commented-only.js', 'named only in a comment');
		self::assertFileDoesNotExist($this->base . '/stage/bin/deploy.sh', 'bin_never');
	}

	public function testScriptsNamedInComposerJsonAreShipped(): void
	{
		// A PHP package names its commands in composer.json "bin"; a snapshot without them ships a package whose commands
		// composer cannot install (sybered/plathix#1714: the public core-tests lost bin/ this way).
		$this->put('composer.json', "{\"bin\":[\"bin/check-thing\"]}\n");
		$this->put('bin/check-thing', "#!/usr/bin/env php\n<?php\n");
		$this->git('add', '-A');
		$this->git('-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-q', '-m', 'composer');

		[ $rc, , $err ] = $this->stage($this->profile([ 'snapshot_paths' => [ 'main.php', 'src', 'tests', 'package.json', 'composer.json' ] ]));

		self::assertSame(0, $rc, $err);
		self::assertFileExists($this->base . '/stage/bin/check-thing', 'named by composer.json');
	}

	public function testSweepKeepMarkersAreTakenOffAndRecordedButTestsShipAsWritten(): void
	{
		self::assertSame(0, $this->stage()[0]);
		self::assertSame("<?php\n\$pattern = 'MARK';\n\$y = 2;\n", $this->staged('src/A.php'));
		self::assertSame("src/A.php\t\$pattern = 'MARK';\n", (string) file_get_contents($this->base . '/allow'));
		self::assertSame("it('keeps # sweep:keep', () => {}); # sweep:keep\n", $this->staged('src/__tests__/a.test.js'));
		self::assertSame("<?php // as written\n", $this->staged('tests/T.php'));
	}

	public function testAnUnclassifiedOrMissingEntryOrADirtyTreeStopsTheRun(): void
	{
		$this->put('stray.txt', "x\n");
		$this->git('add', 'stray.txt');
		$this->git('-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-q', '-m', 'stray');
		[ $rc, , $err ] = $this->stage();
		self::assertSame(1, $rc);
		self::assertStringContainsString('stray.txt', $err);

		[ $rc, , $err ] = $this->stage($this->profile([ 'never' => [ 'notes' => 'n', 'bin' => 'b', 'PUBLIC-README.md' => 'g', 'stray.txt' => 's' ], 'snapshot_paths' => [ 'main.php', 'src', 'tests', 'package.json', 'gone' ] ]));
		self::assertSame(1, $rc);
		self::assertStringContainsString('gone', $err);

		$this->put('main.php', "<?php // changed\n");
		[ $rc, , $err ] = $this->stage($this->profile([ 'never' => [ 'notes' => 'n', 'bin' => 'b', 'PUBLIC-README.md' => 'g', 'stray.txt' => 's' ] ]));
		self::assertSame(1, $rc, 'a working tree that differs from HEAD');
		self::assertStringContainsString('HEAD', $err);
	}

	public function testAMissingDataRootOrAnUnreadableProfileIsARefusal(): void
	{
		[ $rc, , $err ] = $this->stage($this->profile([ 'bin_roots' => [ 'absent.json' ] ]));
		self::assertSame(1, $rc);
		self::assertStringContainsString('BLOCKED: ', $err);
		self::assertStringContainsString('bin/absent.json', $err);
		self::assertSame(1, $this->stage($this->base . '/no-profile.json')[0]);
		self::assertSame(1, $this->stage($this->profile([ 'snapshot_paths' => [] ]))[0]);
		self::assertSame(2, CoreBin::run('publish-snapshot', [ 'stage', $this->repo ])[0]);
	}

	public function testInternalReferenceTagsAreCutFromCommentsOnlyAndTestsStayAsWritten(): void
	{
		$this->put('src/B.php', "<?php\n/* see @ref(TICKET-1) the plan */\n// TICKET-22: why  \n\$code = 'TICKET-3';\n\$a = foo(); // TICKET-4 tail\n  'message TICKET-5 here',\n\$z = y();   //    TICKET-15 spaced\n");
		$this->put('src/b.test.js', "// TICKET-6 kept as written\n");
		$this->put('src/c.js', "describe('TICKET-7 title', () => {});\n");
		$this->put('src/d.yml', "# TICKET-8 note\nkey: TICKET-9 # TICKET-10 tail\n");
		$this->put('src/e.sh', "echo TICKET-11 # TICKET-12 tail\n");
		$this->put('src/f.xml', "<a><!-- TICKET-13 --></a>TICKET-14\n");
		$this->git('add', '-A');
		$this->git('-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-q', '-m', 'refs');
		$rules = $this->base . '/strip.json';
		file_put_contents($rules, (string) json_encode([ 'marker' => 'TICKET-[0-9]+', 'wrapper' => '@ref\\([^()]*\\)[:,;]?[ \\t]?', 'anchor' => '[;)]', 'collapse_joint' => true ]));
		[ $rc, $out, $err ] = CoreBin::run('publish-snapshot', [ 'stage', $this->repo, $this->base . '/stage', '--profile=' . $this->profile(), '--allowlist=' . $this->base . '/allow', '--strip-rules=' . $rules ]);
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('STRIPPED=', $out);
		self::assertSame("<?php\n/* see the plan */\n// [internal]: why\n\$code = 'TICKET-3';\n\$a = foo(); // [internal] tail\n  'message [internal] here',\n\$z = y();   // [internal] spaced\n", $this->staged('src/B.php'));
		self::assertSame("// TICKET-6 kept as written\n", $this->staged('src/b.test.js'), 'tests ship as written');
		self::assertSame("describe('[internal] title', () => {});\n", $this->staged('src/c.js'));
		self::assertSame("# [internal] note\nkey: TICKET-9 # [internal] tail\n", $this->staged('src/d.yml'));
		self::assertSame("echo TICKET-11 # [internal] tail\n", $this->staged('src/e.sh'));
		self::assertSame("<a><!-- [internal] --></a>TICKET-14\n", $this->staged('src/f.xml'));
		self::assertSame(1, CoreBin::run('publish-snapshot', [ 'stage', $this->repo, $this->base . '/stage2', '--profile=' . $this->profile(), '--strip-rules=' . $this->base . '/absent.json' ])[0], 'unreadable rules');
	}

	public function testTheCheckRunsTheCoreTestsGatesOverTheSnapshot(): void
	{
		self::assertSame(0, $this->stage()[0]);
		$rules = $this->base . '/sweep.json';
		file_put_contents($rules, (string) json_encode([ 'classes' => [ [ 'message' => 'marker found', 'pattern' => 'FORBIDDEN-[0-9]+', 'globs' => [ '!**/{root}/tests/**' ] ] ] ]));
		$env   = [ 'PLX_GATES_PATH' => dirname(__DIR__) . '/bin' ];
		$check = fn (): array => CoreBin::run('publish-snapshot', [ 'check', $this->repo, $this->base . '/stage', '--profile=' . $this->base . '/profile.json', '--sweep-rules=' . $rules, '--allowlist=' . $this->base . '/allow' ], $env);

		[ $rc, $out, $err ] = $check();
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('CHECKED=', $out);

		file_put_contents($this->base . '/stage/src/A.php', "<?php // FORBIDDEN-1\n");
		file_put_contents($this->base . '/stage/stray.txt', "x\n");
		[ $rc, , $err ] = $check();
		self::assertSame(1, $rc);
		self::assertStringContainsString('BLOCKED: marker found:', $err);
		self::assertStringContainsString('not in the declared composition: stray.txt', $err);
		self::assertStringContainsString('failures: 2', $err, 'every gate runs');

		[ $rc, , $err ] = CoreBin::run('publish-snapshot', [ 'check', $this->repo, $this->base . '/stage', '--profile=' . $this->base . '/profile.json', '--sweep-rules=' . $rules ], [ 'PLX_GATES_PATH' => $this->base . '/no-gates' ]);
		self::assertSame(1, $rc, 'a gate that is not installed is not a pass');
		self::assertStringContainsString('is not installed', $err);
		self::assertSame(2, CoreBin::run('publish-snapshot', [ 'check', $this->repo, $this->base . '/stage' ])[0], 'no sweep rules');
	}

	public function testProfileOptOutsForCommentlessFilesAreExactAndNeverStale(): void
	{
		self::assertSame(0, $this->stage($this->profile([ 'sweep_keep' => [ 'bin/data.json' => [ '{}' ] ] ]))[0]);
		self::assertSame("src/A.php\t\$pattern = 'MARK';\nbin/data.json\t{}\n", (string) file_get_contents($this->base . '/allow'));
		[ $rc, , $err ] = $this->stage($this->profile([ 'sweep_keep' => [ 'bin/data.json' => [ '{"gone": 1}' ] ] ]));
		self::assertSame(1, $rc);
		self::assertStringContainsString('the permission is stale', $err);
		self::assertSame(1, $this->stage($this->profile([ 'sweep_keep' => [ 'bin/data.json' => '{}' ] ]))[0], 'a list of lines, not a string');
	}
}

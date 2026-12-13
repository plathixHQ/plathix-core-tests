<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Support\Process;
use Plathix\DevBin\Support\TreeFiles;

/**
 * Translation and verification steps inside the build: `i18n-build`, `i18n-copy`, `gate`. WP-CLI is a stub (returns prepared
 * `.pot` and JSON), while gettext and `zip` are real.
 */
final class BuildZipI18nTest extends TestCase
{
	private PluginTree $tree;

	private string $dir;

	protected function setUp(): void
	{
		foreach ([ 'msgmerge', 'msgattrib', 'msgcat' ] as $tool) {
			if (Process::run([ 'which', $tool ])['code'] !== 0) {
				self::markTestSkipped('GNU gettext is not installed');
			}
		}
		$this->dir  = sys_get_temp_dir() . '/plx-bzi-' . bin2hex(random_bytes(4));
		$this->tree = new PluginTree('plathix');
		mkdir($this->dir . '/json', 0700, true);
		file_put_contents($this->dir . '/wp', "#!/usr/bin/env php\n<?php\n\$a = array_slice(\$argv, 1);\nif (\$a[0] === 'i18n' && ( \$a[1] ?? '' ) === '--help') { exit(0); }\nif (\$a[0] === 'help') { echo \"OPTIONS\\n\"; exit(0); }\nif (\$a[1] === 'make-pot') { copy(getenv('FAKE_POT'), \$a[3]); exit(0); }\nif (\$a[1] === 'make-json') { exit(0); }\nif (\$a[1] === 'make-mo') { touch(rtrim(\$a[2], '/') . '/plx-ru_RU.mo'); exit(0); }\nexit(1);\n");
		chmod($this->dir . '/wp', 0755);
		file_put_contents($this->dir . '/fake.pot', "msgid \"\"\nmsgstr \"\"\n\"Project-Id-Version: x\\n\"\n\"POT-Creation-Date: 2026-01-01 10:00:00+00:00\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\nmsgid \"Apple\"\nmsgstr \"\"\n");
		$this->tree->put('plathix.php', "<?php\n/**\n * Plugin Name: T\n * Version:           1.0.0\n */\n");
		$this->tree->put('includes/bootstrap.php', "<?php\ndefine('PLATHIX_VERSION', '1.0.0');\n");
		$this->tree->put('readme.txt', "=== T ===\nStable tag: 1.0.0\n");
		$this->tree->put('bin/build-i18n.config.json', (string) json_encode([ 'text_domain' => 'plx', 'locales' => [ 'ru_RU' ], 'source_paths' => [ 'src' ], 'exclude_paths' => [], 'bundle_map' => new \stdClass() ]));
		$this->tree->put('bin/zip-profile.json', (string) json_encode([ 'dev_only_dirs' => [], 'build_only_paths' => [] ]));
		// The verification command lives in the product's development-tools installation.
		$this->tree->put('tests/dev-tools.php', "<?php\nreturn dirname(__DIR__) . '/tools/dev/vendor';\n");
		$this->tree->put('tools/dev/vendor/bin/check-seen', "#!/bin/sh\necho \"seen \$1 \$2\" >> \"\$CALLS\"\n[ -f \"\$1/plx-ru_RU.po\" ] || exit 7\n");
		chmod($this->tree->root . '/tools/dev/vendor/bin/check-seen', 0755);
		mkdir($this->tree->root . '/languages', 0700);
		Process::run([ 'git', '-C', $this->tree->root, 'init', '-q' ]);
		Process::run([ 'git', '-C', $this->tree->root, 'add', 'plathix.php', 'includes', 'readme.txt', 'uninstall.php' ]);
		Process::run([ 'git', '-C', $this->tree->root, '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'init' ]);
	}

	protected function tearDown(): void
	{
		$this->tree->remove();
		TempTree::remove($this->dir);
	}

	/** @param list<mixed> $steps */
	private function profile(array $steps): void
	{
		$this->tree->put('bin/build-profile.json', (string) json_encode([
			'top_dir' => 'plathix', 'stage_prefix' => 'plx-bzi-test', 'name' => 'plathix-{build_version}{test_suffix}.zip',
			'latest' => 'builds/latest-{kind}.zip', 'excludes' => [ '.git', 'bin', 'builds', 'vendor', 'languages', '*.zip' ], 'steps' => $steps, 'verify' => [],
		]));
	}

	/** @return array{0:int,1:string,2:string} */
	private function build(string $kind = 'test'): array
	{
		return CoreBin::run('build-zip', [ $this->tree->root, $kind ], [ 'WP_CLI_BIN' => $this->dir . '/wp', 'FAKE_POT' => $this->dir . '/fake.pot', 'CALLS' => $this->dir . '/calls' ]);
	}

	/** @return list<string> */
	private function names(string $out): array
	{
		if (preg_match('/^OUT=(.+)$/m', $out, $m) !== 1) {
			self::fail('the build report does not contain OUT=');
		}
		$zip = new \ZipArchive();
		$zip->open($m[1]);
		$names = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$names[] = (string) $zip->getNameIndex($i);
		}
		$zip->close();
		sort($names);
		return $names;
	}

	public function testBuiltTranslationsAreCopiedAndSourceCatalogsAreDropped(): void
	{
		$this->profile([ 'stage', [ 'step' => 'i18n-build' ], [ 'step' => 'i18n-copy', 'to' => 'languages', 'drop' => [ '.po', '.pot' ] ] ]);
		[ $rc, $out, $err ] = $this->build();
		self::assertSame(0, $rc, $err);
		$names = $this->names($out);
		self::assertContains('plathix/languages/plx-ru_RU.mo', $names);
		self::assertNotContains('plathix/languages/plx-ru_RU.po', $names);
		self::assertNotContains('plathix/languages/plx.pot', $names);
	}

	public function testAGateStepSeesTheBuiltTranslationsDirectory(): void
	{
		$this->profile([ 'stage', [ 'step' => 'i18n-build' ], [ 'step' => 'gate', 'command' => 'check-seen', 'args' => [ '{i18n}', '{version}' ] ] ]);
		[ $rc, , $err ] = $this->build();
		self::assertSame(0, $rc, $err);
		self::assertMatchesRegularExpression('~^seen /\S+ 1\.0\.0$~m', (string) file_get_contents($this->dir . '/calls'));
	}

	public function testAFailingGateStepStopsTheBuild(): void
	{
		$this->profile([ 'stage', [ 'step' => 'gate', 'command' => 'check-seen', 'args' => [ '{tree}', '' ] ] ]);
		[ $rc, , $err ] = $this->build();
		self::assertSame(1, $rc);
		self::assertStringContainsString('the verification check-seen failed (rc=7)', $err);
		foreach (glob(sys_get_temp_dir() . '/plx-bzi-test.*') ?: [] as $left) {
			TreeFiles::remove($left);
		}
	}

	public function testCopyWithoutBuildAndAGeneratorFailureAreRefused(): void
	{
		$this->profile([ 'stage', [ 'step' => 'i18n-copy' ] ]);
		self::assertStringContainsString('i18n-build did not run', $this->build()[2]);
		$this->profile([ 'stage', [ 'step' => 'i18n-build' ] ]);
		unlink($this->tree->root . '/bin/build-i18n.config.json');
		[ $rc, , $err ] = $this->build();
		self::assertSame(1, $rc);
		self::assertStringContainsString('BUILD BLOCKED: build-i18n failed — translations could not be built', $err);
		foreach (glob(sys_get_temp_dir() . '/plx-bzi-test.*') ?: [] as $left) {
			TreeFiles::remove($left);
		}
	}

	public function testReleaseRefusesACatalogThatIsNotInSyncWithTheCode(): void
	{
		$this->profile([ 'stage', [ 'step' => 'i18n-build' ] ]);
		file_put_contents($this->tree->root . '/languages/plx-ru_RU.po', "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\nmsgid \"Stale\"\nmsgstr \"Old\"\n");
		Process::run([ 'git', '-C', $this->tree->root, 'add', 'languages' ]);
		Process::run([ 'git', '-C', $this->tree->root, '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'catalog' ]);
		self::assertSame(0, $this->build('test')[0], 'a catalog mismatch does not block the test build');
		sleep(1);
		[ $rc, , $err ] = $this->build('release');
		self::assertSame(1, $rc);
		self::assertStringContainsString('the committed translation catalog is not in sync with the code', $err);
		foreach (glob(sys_get_temp_dir() . '/plx-bzi-test.*') ?: [] as $left) {
			TreeFiles::remove($left);
		}
	}
}

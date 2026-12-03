<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Support\Process;

/**
 * Вид сборки `analysis`: свой профиль `bin/analysis-profile.json` (шаги продукта, здесь без `scope-vendor`), имя артефакта с
 * `-analysis`, исходники в архиве — как в репозитории, не изолированные.
 */
final class BuildZipAnalysisTest extends TestCase
{
	private PluginTree $tree;

	protected function setUp(): void
	{
		$this->tree = new PluginTree('plathix');
		$this->tree->put('plathix.php', "<?php\n/**\n * Plugin Name: T\n * Version:           1.0.0\n */\n");
		$this->tree->put('src/Dev/Rule.php', "<?php\nnamespace Plathix\\Dev;\nfinal class Rule {}\n");
		$this->tree->put('src/A.php', "<?php\nnamespace Plathix;\nfinal class A { public function x() { return is_multisite(); } }\n");
		$profile = [
			'top_dir'      => 'plathix',
			'stage_prefix' => 'plx-bza-test',
			'name'         => 'plathix-{build_version}{test_suffix}.zip',
			'latest'       => 'builds/latest-{kind}.zip',
			'excludes'     => [ '.git', 'bin', 'builds', '*.zip' ],
			'steps'        => [ 'work-tree', 'stage', [ 'step' => 'assemble' ], 'build-info' ],
			'verify'       => [],
		];
		$this->tree->put('bin/analysis-profile.json', (string) json_encode($profile));
		$this->tree->put('bin/zip-profile.json', (string) json_encode([ 'dev_only_dirs' => [ 'src/Dev' ], 'build_only_paths' => [] ]));
		Process::run([ 'git', '-C', $this->tree->root, 'init', '-q' ]);
		Process::run([ 'git', '-C', $this->tree->root, 'add', 'plathix.php', 'src' ]);
		Process::run([ 'git', '-C', $this->tree->root, '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'init' ]);
	}

	protected function tearDown(): void
	{
		$this->tree->remove();
	}

	public function testAnalysisBuildsFromItsOwnProfileAndKeepsTheSourcesAsTheyAre(): void
	{
		[ $rc, $out, $err ] = CoreBin::run('build-zip', [ $this->tree->root, 'analysis' ], []);
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('-analysis.zip', $out);
		self::assertStringContainsString('builds/latest-analysis.zip', $out);
		self::assertSame(1, preg_match('/^OUT=(.+)$/m', $out, $m));
		$zip = new \ZipArchive();
		self::assertTrue($zip->open((string) ($m[1] ?? '')));
		self::assertStringContainsString('return is_multisite();', (string) $zip->getFromName('plathix/src/A.php'), 'src is not scoped: the function is not fully qualified');
		self::assertNotFalse($zip->getFromName('plathix/src/Dev/Rule.php'), 'a dev-only directory of the product stays in the analysis tree');
		$zip->close();
	}

	public function testAnalysisWithoutItsProfileStopsAndNamesIt(): void
	{
		unlink($this->tree->root . '/bin/analysis-profile.json');
		[ $rc, , $err ] = CoreBin::run('build-zip', [ $this->tree->root, 'analysis' ], []);
		self::assertSame(1, $rc);
		self::assertStringContainsString('analysis-profile.json', $err);
	}

	public function testAnUnknownKindIsAUsageError(): void
	{
		[ $rc, , $err ] = CoreBin::run('build-zip', [ $this->tree->root, 'nope' ], []);
		self::assertSame(2, $rc);
		self::assertStringContainsString('[test|release|analysis]', $err);
	}
}

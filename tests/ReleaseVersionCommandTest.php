<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\ReleaseVersion\Command;

/**
 * Version in the built artifact: clean in all places. Artifacts are real ZIPs and stage directories in a temporary directory.
 */
final class ReleaseVersionCommandTest extends TestCase
{
	private string $dir;

	/** @var array<string,PluginTree> */
	private array $trees = [];

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-relver-' . bin2hex(random_bytes(4));
		mkdir($this->dir, 0700);
	}

	protected function tearDown(): void
	{
		foreach ($this->trees as $tree) {
			$tree->remove();
		}
		TempTree::remove($this->dir);
	}

	private function product(string $slug): PluginTree
	{
		return $this->trees[ $slug ] ??= new PluginTree($slug);
	}

	/** @return array<string,string> */
	private function files(string $slug, string $version = '2.3.4', string $stable = '2.3.4'): array
	{
		$const = $slug === 'plathix' ? 'PLATHIX_VERSION' : 'PLATHIX_PRO_VERSION';
		$files = [
			$slug . '.php'           => "<?php\n/**\n * Plugin Name: T\n * Version:           {$version}\n */\n",
			'includes/bootstrap.php' => "<?php\ndefine('{$const}', '{$version}');\n",
		];
		if ($slug === 'plathix') {
			$files['readme.txt'] = "=== T ===\nStable tag: {$stable}\n";
		}
		return $files;
	}

	/** @param array<string,string> $files */
	private function zip(string $slug, array $files): string
	{
		$path = $this->dir . '/' . $slug . '.zip';
		$zip  = new \ZipArchive();
		$zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
		foreach ($files as $rel => $text) {
			$zip->addFromString($slug . '/' . $rel, $text);
		}
		$zip->close();
		return $path;
	}

	/** @param array<string,string> $files */
	private function stage(string $slug, array $files): string
	{
		$dir = $this->dir . '/stage-' . $slug;
		foreach ($files as $rel => $text) {
			@mkdir(dirname($dir . '/' . $rel), 0700, true);
			file_put_contents($dir . '/' . $rel, $text);
		}
		return $dir;
	}

	/** @return array{0:int,1:string} */
	private function check(string $slug, string $artifact, string $version = '2.3.4'): array
	{
		[ $rc, , $err ] = CommandRunner::run(new Command(), [ $this->product($slug)->root, $artifact, $version ]);
		return [ $rc, $err ];
	}

	public function testCleanFreeAndProArtifactsPassAsZipAndAsStageDirectory(): void
	{
		foreach ([ 'plathix', 'plathix-pro' ] as $slug) {
			self::assertSame(0, $this->check($slug, $this->zip($slug, $this->files($slug)))[0], $slug . ' zip');
			self::assertSame(0, $this->check($slug, $this->stage($slug, $this->files($slug)))[0], $slug . ' stage');
		}
	}

	public function testTimestampJunkInTheHeaderConstantOrStableTagIsRejectedEachSeparately(): void
	{
		[ $rc, $err ] = $this->check('plathix', $this->zip('plathix', $this->files('plathix', '2.3.4.20261130101010')));
		self::assertSame(1, $rc);
		self::assertStringContainsString("Version in plathix.php does not equal the clean '2.3.4' (timestamp junk?)", $err);
		self::assertStringContainsString("the version in includes/bootstrap.php (define('PLATHIX_VERSION', '{version}');) does not equal the clean '2.3.4'", $err);
		[ $rc, $err ] = $this->check('plathix', $this->zip('plathix', $this->files('plathix', '2.3.4', '2.3.4.1')));
		self::assertSame(1, $rc);
		self::assertSame("Stable tag in readme.txt does not equal the clean '2.3.4'\n", $err);
	}

	public function testProIgnoresReadmeAndUsesItsOwnConstant(): void
	{
		$files               = $this->files('plathix-pro');
		$files['readme.txt'] = str_repeat('x', 20000);
		self::assertSame(0, $this->check('plathix-pro', $this->zip('plathix-pro', $files))[0], 'PRO is not on WP.org: readme is not checked');
		$files['includes/bootstrap.php'] = "<?php\ndefine('PLATHIX_VERSION', '2.3.4');\n";
		[ $rc, $err ] = $this->check('plathix-pro', $this->zip('plathix-pro', $files));
		self::assertSame(1, $rc);
		self::assertStringContainsString("the version in includes/bootstrap.php (define('PLATHIX_PRO_VERSION', '{version}');) does not equal the clean '2.3.4'", $err);
	}

	/**
	 * Free keeps its version in a class constant, not in bootstrap: the place comes from the profile,
	 * and a bootstrap file is neither read nor required.
	 */
	public function testTheVersionIsCheckedAtThePlaceTheProfileNames(): void
	{
		$this->product('plathix')->placeVersion([ 'file' => 'src/Infrastructure/PluginPaths.php', 'template' => "public const VERSION = '{version}';" ]);
		$files = $this->files('plathix');
		unset($files['includes/bootstrap.php']);
		$files['src/Infrastructure/PluginPaths.php'] = "<?php
final class PluginPaths
{
	public const VERSION = '2.3.4';
}
";
		self::assertSame([ 0, '' ], $this->check('plathix', $this->zip('plathix', $files)));

		$files['src/Infrastructure/PluginPaths.php'] = "<?php
final class PluginPaths
{
	public const VERSION = '2.3.4.20261219';
}
";
		[ $rc, $err ] = $this->check('plathix', $this->zip('plathix', $files));
		self::assertSame(1, $rc);
		self::assertSame("the version in src/Infrastructure/PluginPaths.php (public const VERSION = '{version}';) does not equal the clean '2.3.4'\n", $err);

		unset($files['src/Infrastructure/PluginPaths.php']);
		self::assertSame(2, $this->check('plathix', $this->zip('plathix', $files))[0], 'the file of the version place is missing from the artifact');
	}

	/** @return array<string,array{0:mixed}> */
	public static function malformedPlaces(): array
	{
		return [
			'no placeholder'      => [ [ 'file' => 'includes/bootstrap.php', 'template' => "define('PLATHIX_VERSION', '2.3.4');" ] ],
			'two placeholders'    => [ [ 'file' => 'includes/bootstrap.php', 'template' => '{version} {version}' ] ],
			'parent directory'    => [ [ 'file' => '../bootstrap.php', 'template' => "'{version}'" ] ],
			'absolute path'       => [ [ 'file' => '/etc/bootstrap.php', 'template' => "'{version}'" ] ],
			'empty file'          => [ [ 'file' => '', 'template' => "'{version}'" ] ],
			'not an object'       => [ 'includes/bootstrap.php' ],
		];
	}

	/** @dataProvider malformedPlaces */
	public function testAMalformedVersionPlaceMakesTheCheckImpossible(mixed $place): void
	{
		$this->product('plathix')->placeVersion($place);
		[ $rc, $err ] = $this->check('plathix', $this->zip('plathix', $this->files('plathix')));
		self::assertSame(2, $rc);
		self::assertStringContainsString('lacks version_place', $err);
	}

	public function testReadmeOverTenKilobytesIsRejected(): void
	{
		$files               = $this->files('plathix');
		$files['readme.txt'] = "=== T ===\nStable tag: 2.3.4\n" . str_repeat('a', 10000);
		[ $rc, $err ] = $this->check('plathix', $this->zip('plathix', $files));
		self::assertSame(1, $rc);
		self::assertStringContainsString('readme.txt exceeds 10000 bytes', $err);
	}

	public function testMissingFileProfileOrArtifactAndBadArgumentsAreRefused(): void
	{
		$files = $this->files('plathix');
		unset($files['includes/bootstrap.php']);
		self::assertSame(2, $this->check('plathix', $this->zip('plathix', $files))[0]);
		self::assertSame(2, $this->check('plathix', $this->dir . '/nope.zip')[0]);
		unlink($this->product('plathix')->root . '/bin/product-profile.json');
		self::assertSame(2, $this->check('plathix', $this->zip('plathix', $this->files('plathix')))[0]);
		self::assertSame(2, CommandRunner::run(new Command(), [ 'only-one' ])[0]);
		self::assertSame(2, CommandRunner::run(new Command(), [ 'a', 'b', 'not-a-version' ])[0]);
	}

	public function testVersionWithTrailingNewlineArgumentIsRefused(): void
	{
		self::assertSame(2, CommandRunner::run(new Command(), [ $this->product('plathix')->root, $this->dir, "2.3.4\n" ])[0]);
	}
}

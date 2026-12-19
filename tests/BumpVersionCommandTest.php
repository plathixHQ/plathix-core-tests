<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

final class BumpVersionCommandTest extends TestCase
{
	private PluginTree $tree;

	protected function tearDown(): void
	{
		if (isset($this->tree)) {
			$this->tree->remove();
		}
	}

	private function freeTree(): PluginTree
	{
		$tree = new PluginTree('plathix');
		$tree->put('plathix.php', "<?php\n/**\n * Plugin Name:       Test\n * Version:           1.0.0\n * Requires PHP:      8.1\n */\n");
		$tree->put('includes/bootstrap.php', "<?php\ndefine('PLATHIX_VERSION', '1.0.0');\ndefine('OTHER', '1.0.0');\n");
		$tree->put('readme.txt', "=== Test ===\nStable tag: 1.0.0\nRequires PHP: 8.1\n");
		return $tree;
	}

	private function proTree(): PluginTree
	{
		$tree = new PluginTree('plathix-pro');
		$tree->put('plathix-pro.php', "<?php\n/**\n * Plugin Name:       Test Pro\n * Version:           1.0.0\n */\n");
		$tree->put('includes/bootstrap.php', "<?php\ndefine('PLATHIX_PRO_VERSION', '1.0.0');\n");
		return $tree;
	}

	/** A Free tree that keeps its version in a class constant, as the profile says; it has no bootstrap file. */
	private function classConstantTree(): PluginTree
	{
		$tree = new PluginTree('plathix');
		$tree->placeVersion([ 'file' => 'src/Infrastructure/PluginPaths.php', 'template' => "public const VERSION = '{version}';" ]);
		$tree->put('plathix.php', "<?php\n/**\n * Plugin Name:       Test\n * Version:           1.0.0\n */\n");
		$tree->put('src/Infrastructure/PluginPaths.php', "<?php\nfinal class PluginPaths\n{\n\tpublic const VERSION = '1.0.0';\n\tpublic const OTHER = '1.0.0';\n}\n");
		$tree->put('readme.txt', "=== Test ===\nStable tag: 1.0.0\n");
		return $tree;
	}

	/** @return array<string,string> relative path → contents of all tree files */
	private function snapshot(PluginTree $tree): array
	{
		$out = [];
		foreach ([ 'plathix.php', 'plathix-pro.php', 'includes/bootstrap.php', 'src/Infrastructure/PluginPaths.php', 'readme.txt', 'uninstall.php' ] as $rel) {
			if (is_file($tree->root . '/' . $rel)) {
				$out[ $rel ] = (string) file_get_contents($tree->root . '/' . $rel);
			}
		}
		return $out;
	}

	public function testFreeTreeIsBumpedInAllThreePlacesAndNothingElseChanges(): void
	{
		$this->tree = $this->freeTree();
		[ $rc, $out ] = CoreBin::run('bump-version', [ $this->tree->root, '2.3.4' ]);
		self::assertSame(0, $rc);
		self::assertSame("plathix version bumped: 1.0.0 -> 2.3.4\n  updated: plathix.php\n  updated: includes/bootstrap.php\n  updated: readme.txt\n", $out);
		$after = $this->snapshot($this->tree);
		self::assertStringContainsString(" * Version:           2.3.4\n", $after['plathix.php']);
		self::assertStringContainsString("define('PLATHIX_VERSION', '2.3.4');\ndefine('OTHER', '1.0.0');", $after['includes/bootstrap.php']);
		self::assertStringContainsString("Stable tag: 2.3.4\nRequires PHP: 8.1", $after['readme.txt']);
	}

	public function testFreeProfileWithAClassConstantBumpsThatConstantAndNeedsNoBootstrap(): void
	{
		$this->tree = $this->classConstantTree();
		[ $rc, $out, $err ] = CoreBin::run('bump-version', [ $this->tree->root, '2.3.4' ]);
		self::assertSame(0, $rc, $err);
		self::assertSame("plathix version bumped: 1.0.0 -> 2.3.4\n  updated: plathix.php\n  updated: src/Infrastructure/PluginPaths.php\n  updated: readme.txt\n", $out);
		$after = $this->snapshot($this->tree);
		self::assertStringContainsString("\tpublic const VERSION = '2.3.4';\n\tpublic const OTHER = '1.0.0';", $after['src/Infrastructure/PluginPaths.php']);
		self::assertArrayNotHasKey('includes/bootstrap.php', $after, 'the tool creates no file of its own');
		self::assertStringContainsString(" * Version:           2.3.4\n", $after['plathix.php']);
		self::assertStringContainsString('Stable tag: 2.3.4', $after['readme.txt']);
	}

	/**
	 * The profile names a file that holds no version line: the command refuses with exit 2 and no file is touched — the main
	 * file and the readme, which it could have bumped, stay as they were.
	 */
	public function testProfilePointingAtAFileWithoutTheVersionIsRefusedAndNothingIsChanged(): void
	{
		$this->tree = $this->classConstantTree();
		$this->tree->put('src/Infrastructure/PluginPaths.php', "<?php\nfinal class PluginPaths\n{\n\tpublic const OTHER = '1.0.0';\n}\n");
		$before = $this->snapshot($this->tree);
		[ $rc, $out, $err ] = CoreBin::run('bump-version', [ $this->tree->root, '2.3.4' ]);
		self::assertSame(2, $rc);
		self::assertSame('', $out);
		self::assertStringContainsString("public const VERSION = '{version}'; in src/Infrastructure/PluginPaths.php", $err);
		self::assertSame($before, $this->snapshot($this->tree));
	}

	public function testProfilePointingAtAMissingFileIsRefusedAndNothingIsChanged(): void
	{
		$this->tree = $this->classConstantTree();
		unlink($this->tree->root . '/src/Infrastructure/PluginPaths.php');
		$before = $this->snapshot($this->tree);
		[ $rc, , $err ] = CoreBin::run('bump-version', [ $this->tree->root, '2.3.4' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('expected file not found', $err);
		self::assertSame($before, $this->snapshot($this->tree));
	}

	/** @return array<string,array{0:mixed}> */
	public static function malformedPlaces(): array
	{
		return [
			'missing'          => [ null ],
			'no placeholder'   => [ [ 'file' => 'includes/bootstrap.php', 'template' => "define('PLATHIX_VERSION', '1.0.0');" ] ],
			'two placeholders' => [ [ 'file' => 'includes/bootstrap.php', 'template' => '{version}{version}' ] ],
			'parent directory' => [ [ 'file' => '../bootstrap.php', 'template' => "'{version}'" ] ],
		];
	}

	/** @dataProvider malformedPlaces */
	public function testAMalformedVersionPlaceIsRefusedAndNothingIsChanged(mixed $place): void
	{
		$this->tree = $this->freeTree();
		$this->tree->placeVersion($place);
		$before = $this->snapshot($this->tree);
		[ $rc, , $err ] = CoreBin::run('bump-version', [ $this->tree->root, '2.3.4' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('requires version_place', $err);
		self::assertSame($before, $this->snapshot($this->tree));
	}

	public function testProTreeIsBumpedInTwoPlacesAndReadmeIsLeftAlone(): void
	{
		$this->tree = $this->proTree();
		$this->tree->put('readme.txt', "Stable tag: 1.0.0\n");
		[ $rc, $out ] = CoreBin::run('bump-version', [ $this->tree->root, '1.2.0' ]);
		self::assertSame(0, $rc);
		self::assertSame("plathix-pro version bumped: 1.0.0 -> 1.2.0\n  updated: plathix-pro.php\n  updated: includes/bootstrap.php\n", $out);
		$after = $this->snapshot($this->tree);
		self::assertStringContainsString("define('PLATHIX_PRO_VERSION', '1.2.0');", $after['includes/bootstrap.php']);
		self::assertSame("Stable tag: 1.0.0\n", $after['readme.txt'], 'PRO is not on WP.org: its readme is not a version place');
	}

	public function testRepeatedRunWithSameVersionIsIdempotent(): void
	{
		$this->tree = $this->freeTree();
		CoreBin::run('bump-version', [ $this->tree->root, '2.3.4' ]);
		$first = $this->snapshot($this->tree);
		[ $rc ] = CoreBin::run('bump-version', [ $this->tree->root, '2.3.4' ]);
		self::assertSame(0, $rc);
		self::assertSame($first, $this->snapshot($this->tree));
	}

	/** @return array<string,array{0:list<string>}> */
	public static function badArguments(): array
	{
		return [
			'no arguments'       => [ [] ],
			'version only'       => [ [ '1.2.3' ] ],
			'two-part version'   => [ [ '@root', '1.2' ] ],
			'suffix version'     => [ [ '@root', '1.2.3-rc1' ] ],
			'trailing newline'   => [ [ '@root', "1.2.3\n" ] ],
		];
	}

	/**
	 * @dataProvider badArguments
	 * @param list<string> $args
	 */
	public function testBadArgumentsAreRefusedAndNothingIsChanged(array $args): void
	{
		$this->tree = $this->freeTree();
		$before     = $this->snapshot($this->tree);
		$args       = array_map(fn (string $a): string => $a === '@root' ? $this->tree->root : $a, $args);
		[ $rc, , $err ] = CoreBin::run('bump-version', $args);
		self::assertSame(2, $rc);
		self::assertNotSame('', $err);
		self::assertSame($before, $this->snapshot($this->tree));
	}

	/** @return array<string,array{0:string,1:string}> */
	public static function brokenTrees(): array
	{
		return [
			'no bootstrap file'   => [ 'includes/bootstrap.php', 'expected file not found' ],
			'no readme (Free)'    => [ 'readme.txt', 'expected file not found' ],
		];
	}

	/** @dataProvider brokenTrees */
	public function testMissingRequiredFileIsRefusedAndNothingIsChanged(string $remove, string $message): void
	{
		$this->tree = $this->freeTree();
		unlink($this->tree->root . '/' . $remove);
		$before = $this->snapshot($this->tree);
		[ $rc, , $err ] = CoreBin::run('bump-version', [ $this->tree->root, '2.3.4' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString($message, $err);
		self::assertSame($before, $this->snapshot($this->tree));
	}

	public function testMainFileWithoutVersionHeaderIsRefused(): void
	{
		$this->tree = $this->freeTree();
		$this->tree->put('plathix.php', "<?php\n/**\n * Plugin Name: Test\n */\n");
		$before = $this->snapshot($this->tree);
		[ $rc, , $err ] = CoreBin::run('bump-version', [ $this->tree->root, '2.3.4' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('could not find current Version', $err);
		self::assertSame($before, $this->snapshot($this->tree));
	}

	/**
	 * The original silently changed nothing and wrote “updated” when no replacement target was found (the constant or
	 * `Stable tag` was missing): the version diverged across files. Here, the command refuses and none of the three files is touched.
	 */
	public function testNothingToReplaceIsRefusedInsteadOfClaimingUpdated(): void
	{
		$this->tree = $this->freeTree();
		$this->tree->put('includes/bootstrap.php', "<?php\ndefine('PLATHIX_OTHER', '1.0.0');\n");
		$before = $this->snapshot($this->tree);
		[ $rc, $out, $err ] = CoreBin::run('bump-version', [ $this->tree->root, '2.3.4' ]);
		self::assertSame(2, $rc);
		self::assertSame('', $out);
		self::assertStringContainsString('PLATHIX_VERSION', $err);
		self::assertSame($before, $this->snapshot($this->tree), 'all-or-nothing: the main file must stay untouched too');

		$this->tree->put('includes/bootstrap.php', "<?php\ndefine('PLATHIX_VERSION', '1.0.0');\n");
		$this->tree->put('readme.txt', "=== Test ===\nno tag here\n");
		$before = $this->snapshot($this->tree);
		[ $rc, , $err ] = CoreBin::run('bump-version', [ $this->tree->root, '2.3.4' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('Stable tag', $err);
		self::assertSame($before, $this->snapshot($this->tree));
	}

	public function testDirectoryWithoutPluginMainFileIsRefused(): void
	{
		$dir = sys_get_temp_dir() . '/plx-empty-' . bin2hex(random_bytes(6));
		mkdir($dir);
		try {
			[ $rc, , $err ] = CoreBin::run('bump-version', [ $dir, '2.3.4' ]);
			self::assertSame(2, $rc);
			self::assertStringContainsString('Plugin Name', $err);
		} finally {
			rmdir($dir);
		}
	}

	public function testProfileCanComeFromAnotherDirectoryForAStageWithoutBin(): void
	{
		$this->tree = $this->freeTree();
		$stage      = sys_get_temp_dir() . '/plx-stage-ver-' . bin2hex(random_bytes(4));
		mkdir($stage . '/includes', 0777, true);
		foreach ([ 'plathix.php', 'includes/bootstrap.php', 'readme.txt' ] as $rel) {
			copy($this->tree->root . '/' . $rel, $stage . '/' . $rel);
		}
		self::assertSame(2, CoreBin::run('bump-version', [ $stage, '2.3.4' ])[0], 'bin/product-profile.json is missing in the stage');
		[ $rc, $out ] = CoreBin::run('bump-version', [ $stage, '2.3.4', '--profile=' . $this->tree->root ]);
		self::assertSame(0, $rc, $out);
		self::assertStringContainsString('Stable tag: 2.3.4', (string) file_get_contents($stage . '/readme.txt'));
		self::assertStringContainsString("'PLATHIX_VERSION', '2.3.4'", (string) file_get_contents($stage . '/includes/bootstrap.php'));
		TempTree::remove($stage);
	}
}

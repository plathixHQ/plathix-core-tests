<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Bump\Command;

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

	/** @return array<string,string> относительный путь → содержимое всех файлов дерева */
	private function snapshot(PluginTree $tree): array
	{
		$out = [];
		foreach ([ 'plathix.php', 'plathix-pro.php', 'includes/bootstrap.php', 'readme.txt', 'uninstall.php' ] as $rel) {
			if (is_file($tree->root . '/' . $rel)) {
				$out[ $rel ] = (string) file_get_contents($tree->root . '/' . $rel);
			}
		}
		return $out;
	}

	public function testFreeTreeIsBumpedInAllThreePlacesAndNothingElseChanges(): void
	{
		$this->tree = $this->freeTree();
		[ $rc, $out ] = CommandRunner::run(new Command(), [ $this->tree->root, '2.3.4' ]);
		self::assertSame(0, $rc);
		self::assertSame("plathix version bumped: 1.0.0 -> 2.3.4\n  updated: plathix.php\n  updated: includes/bootstrap.php\n  updated: readme.txt\n", $out);
		$after = $this->snapshot($this->tree);
		self::assertStringContainsString(" * Version:           2.3.4\n", $after['plathix.php']);
		self::assertStringContainsString("define('PLATHIX_VERSION', '2.3.4');\ndefine('OTHER', '1.0.0');", $after['includes/bootstrap.php']);
		self::assertStringContainsString("Stable tag: 2.3.4\nRequires PHP: 8.1", $after['readme.txt']);
	}

	public function testProTreeIsBumpedInTwoPlacesAndReadmeIsLeftAlone(): void
	{
		$this->tree = $this->proTree();
		$this->tree->put('readme.txt', "Stable tag: 1.0.0\n");
		[ $rc, $out ] = CommandRunner::run(new Command(), [ $this->tree->root, '1.2.0' ]);
		self::assertSame(0, $rc);
		self::assertSame("plathix-pro version bumped: 1.0.0 -> 1.2.0\n  updated: plathix-pro.php\n  updated: includes/bootstrap.php\n", $out);
		$after = $this->snapshot($this->tree);
		self::assertStringContainsString("define('PLATHIX_PRO_VERSION', '1.2.0');", $after['includes/bootstrap.php']);
		self::assertSame("Stable tag: 1.0.0\n", $after['readme.txt'], 'PRO is not on WP.org: its readme is not a version place');
	}

	public function testRepeatedRunWithSameVersionIsIdempotent(): void
	{
		$this->tree = $this->freeTree();
		CommandRunner::run(new Command(), [ $this->tree->root, '2.3.4' ]);
		$first = $this->snapshot($this->tree);
		[ $rc ] = CommandRunner::run(new Command(), [ $this->tree->root, '2.3.4' ]);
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
		[ $rc, , $err ] = CommandRunner::run(new Command(), $args);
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
		[ $rc, , $err ] = CommandRunner::run(new Command(), [ $this->tree->root, '2.3.4' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString($message, $err);
		self::assertSame($before, $this->snapshot($this->tree));
	}

	public function testMainFileWithoutVersionHeaderIsRefused(): void
	{
		$this->tree = $this->freeTree();
		$this->tree->put('plathix.php', "<?php\n/**\n * Plugin Name: Test\n */\n");
		$before = $this->snapshot($this->tree);
		[ $rc, , $err ] = CommandRunner::run(new Command(), [ $this->tree->root, '2.3.4' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('could not find current Version', $err);
		self::assertSame($before, $this->snapshot($this->tree));
	}

	/**
	 * Оригинал молча ничего не менял и писал «updated», когда место замены не нашлось (константы нет, `Stable tag`
	 * нет): версия расходилась по файлам. Здесь — отказ, и ни один из трёх файлов не тронут.
	 */
	public function testNothingToReplaceIsRefusedInsteadOfClaimingUpdated(): void
	{
		$this->tree = $this->freeTree();
		$this->tree->put('includes/bootstrap.php', "<?php\ndefine('PLATHIX_OTHER', '1.0.0');\n");
		$before = $this->snapshot($this->tree);
		[ $rc, $out, $err ] = CommandRunner::run(new Command(), [ $this->tree->root, '2.3.4' ]);
		self::assertSame(2, $rc);
		self::assertSame('', $out);
		self::assertStringContainsString('PLATHIX_VERSION', $err);
		self::assertSame($before, $this->snapshot($this->tree), 'all-or-nothing: the main file must stay untouched too');

		$this->tree->put('includes/bootstrap.php', "<?php\ndefine('PLATHIX_VERSION', '1.0.0');\n");
		$this->tree->put('readme.txt', "=== Test ===\nno tag here\n");
		$before = $this->snapshot($this->tree);
		[ $rc, , $err ] = CommandRunner::run(new Command(), [ $this->tree->root, '2.3.4' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('Stable tag', $err);
		self::assertSame($before, $this->snapshot($this->tree));
	}

	public function testDirectoryWithoutPluginMainFileIsRefused(): void
	{
		$dir = sys_get_temp_dir() . '/plx-empty-' . bin2hex(random_bytes(6));
		mkdir($dir);
		try {
			[ $rc, , $err ] = CommandRunner::run(new Command(), [ $dir, '2.3.4' ]);
			self::assertSame(2, $rc);
			self::assertStringContainsString('Plugin Name', $err);
		} finally {
			rmdir($dir);
		}
	}
}

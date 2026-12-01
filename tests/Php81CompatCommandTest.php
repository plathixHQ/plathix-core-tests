<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Php81\Command as Php81CompatCommand;

final class Php81CompatCommandTest extends TestCase
{
	private PluginTree $tree;

	protected function setUp(): void
	{
		$this->tree = new PluginTree('plathix');
	}

	protected function tearDown(): void
	{
		$this->tree->remove();
	}

	public function testCleanTreeReportsCheckedFileCount(): void
	{
		$this->tree->put('src/Ok.php', "<?php\nclass Ok { public readonly int \$v; function k(): ?int { return \$c ? 1 : null; } }\n");
		[ $rc, $out ] = CommandRunner::run(new Php81CompatCommand(), [ $this->tree->root ]);
		self::assertSame(0, $rc);
		self::assertSame("PHP81 OK: no 8.2-only constructs found (2 files checked).\n", $out);
	}

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function violations(): array
	{
		return [
			'class-level readonly' => [ "<?php\nfinal readonly class A {}\n", 'class-level readonly' ],
			'DNF type'             => [ "<?php\nfunction g((A&B)|C \$x) {}\n", 'DNF type' ],
			'standalone return'    => [ "<?php\nfunction f(): null { return null; }\n", 'return type' ],
			'standalone param'     => [ "<?php\nfunction h(null \$x) {}\n", 'parameter type' ],
		];
	}

	/**
	 * @dataProvider violations
	 */
	public function testEachEightTwoConstructIsReported(string $source, string $needle): void
	{
		$this->tree->put('src/Bad.php', $source);
		[ $rc, , $err ] = CommandRunner::run(new Php81CompatCommand(), [ $this->tree->root ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString($needle, $err);
		self::assertStringContainsString('Bad.php', $err);
	}

	public function testExplicitFileListChecksOnlyThoseFiles(): void
	{
		$this->tree->put('src/Bad.php', "<?php\nfinal readonly class A {}\n");
		$this->tree->put('src/Ok.php', "<?php\nclass Ok {}\n");
		[ $rc ] = CommandRunner::run(new Php81CompatCommand(), [ $this->tree->root, $this->tree->root . '/src/Ok.php' ]);
		self::assertSame(0, $rc);
	}

	public function testNoArgumentsIsUsageError(): void
	{
		[ $rc ] = CommandRunner::run(new Php81CompatCommand(), []);
		self::assertSame(2, $rc);
	}
}

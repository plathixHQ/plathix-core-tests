<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\TestMaskGuards\Command as TestMaskGuardsCommand;

final class TestMaskGuardsCommandTest extends TestCase
{
	private PluginTree $tree;

	protected function tearDown(): void
	{
		$this->tree->remove();
	}

	private const GUARD = "<?php\nif ( ! function_exists( 'foo' ) ) { function foo() {} }\n";

	public function testNewGuardOutsideAllowlistAndBaselineIsReported(): void
	{
		$this->tree = new PluginTree('plathix');
		$this->tree->put('tests/NewTest.php', self::GUARD);
		[ $rc, , $err ] = CommandRunner::run(new TestMaskGuardsCommand(), [ $this->tree->root ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('FAILED tests/NewTest.php', $err);
		self::assertStringContainsString('2:if ( ! function_exists', $err);
	}

	public function testBaselineFileAndAllowlistAreExempt(): void
	{
		$this->tree = new PluginTree('plathix');
		$this->tree->put('tests/OldTest.php', self::GUARD);
		$this->tree->put('tests/stubs.php', self::GUARD);
		$this->tree->put('bin/test-mask-guard-baseline.txt', "tests/OldTest.php\n");
		[ $rc, $out ] = CommandRunner::run(new TestMaskGuardsCommand(), [ $this->tree->root ]);
		self::assertSame(0, $rc);
		self::assertStringContainsString('OK', $out);
	}

	public function testAllowlistIsPerEdition(): void
	{
		$this->tree = new PluginTree('plathix-pro');
		$this->tree->put('tests/ZipTreeCollectorTest.php', self::GUARD);
		[ $rc ] = CommandRunner::run(new TestMaskGuardsCommand(), [ $this->tree->root ]);
		self::assertSame(0, $rc);
		$this->tree->put('tests/MediaTrashTest.php', self::GUARD);
		[ $rc ] = CommandRunner::run(new TestMaskGuardsCommand(), [ $this->tree->root ]);
		self::assertSame(1, $rc, 'file from the Free list is not excluded in PRO');
	}

	public function testUnknownPluginCannotBeCheckedHonestly(): void
	{
		$this->tree = new PluginTree('someone-else');
		[ $rc, , $err ] = CommandRunner::run(new TestMaskGuardsCommand(), [ $this->tree->root ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('someone-else', $err);
	}
}

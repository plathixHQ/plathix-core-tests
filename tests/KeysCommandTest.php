<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Keys\Command as KeysCommand;

final class KeysCommandTest extends TestCase
{
	private PluginTree $tree;

	protected function tearDown(): void
	{
		if (isset($this->tree)) {
			$this->tree->remove();
		}
	}

	public function testCleanFreeTreePasses(): void
	{
		$this->tree = new PluginTree('plathix');
		$this->tree->put('src/A.php', "<?php\nget_transient( Keys::transient( 'x' ) );\n");
		[ $rc, $out ] = CommandRunner::run(new KeysCommand(), [ $this->tree->root ]);
		self::assertSame(0, $rc);
		self::assertSame("Keys check passed\n", $out);
	}

	public function testLiteralKeyInTransientCallIsReportedWithFileAndLine(): void
	{
		$this->tree = new PluginTree('plathix');
		$this->tree->put('src/Bad.php', "<?php\nset_transient( 'plathix_cache_x', 1 );\n");
		[ $rc, $out ] = CommandRunner::run(new KeysCommand(), [ $this->tree->root ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString("src/Bad.php:2:set_transient( 'plathix_cache_x', 1 );", $out);
		self::assertStringContainsString('outside src/Infrastructure/Keys.php', $out);
	}

	public function testOwnerFileIsExemptAndAssignmentOutsideOwnerIsReportedInFree(): void
	{
		$this->tree = new PluginTree('plathix');
		$this->tree->put('src/Infrastructure/Keys.php', "<?php\nset_transient( 'plathix_in_owner', 1 );\n");
		$this->tree->put('src/B.php', "<?php\n\$cache_key = 'plathix_y';\n");
		[ $rc, $out ] = CommandRunner::run(new KeysCommand(), [ $this->tree->root ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('src/B.php:2:', $out);
		self::assertStringNotContainsString('Keys.php:', $out);
	}

	public function testProTreeAllowsAssignmentButNotCallLiteral(): void
	{
		$this->tree = new PluginTree('plathix-pro');
		$this->tree->put('src/B.php', "<?php\n\$cache_key = 'plathix_ok_for_pro';\n");
		[ $rc ] = CommandRunner::run(new KeysCommand(), [ $this->tree->root ]);
		self::assertSame(0, $rc);
		$this->tree->put('src/C.php', "<?php\nget_transient( 'plathix_pro_lit' );\n");
		[ $rc, $out ] = CommandRunner::run(new KeysCommand(), [ $this->tree->root ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('copy-paste literal', $out);
	}

	public function testMissingPathCannotBeCheckedHonestly(): void
	{
		$this->tree = new PluginTree('plathix');
		unlink($this->tree->root . '/uninstall.php');
		[ $rc, , $err ] = CommandRunner::run(new KeysCommand(), [ $this->tree->root ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('uninstall.php', $err);
	}

	public function testNoArgumentsIsUsageError(): void
	{
		[ $rc ] = CommandRunner::run(new KeysCommand(), []);
		self::assertSame(2, $rc);
	}
}

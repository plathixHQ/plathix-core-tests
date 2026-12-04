<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\OptionWriteOrphans\Command as OptionWriteOrphansCommand;

final class OptionWriteOrphansCommandTest extends TestCase
{
	private PluginTree $tree;

	protected function tearDown(): void
	{
		$this->tree->remove();
	}

	public function testWrittenAndReadKeyIsNotAnOrphan(): void
	{
		$this->tree = new PluginTree('plathix');
		$this->tree->put('src/A.php', "<?php\nupdate_option( 'plathix_lit', 1 );\nget_option( 'plathix_lit' );\n");
		[ $rc, $out ] = CommandRunner::run(new OptionWriteOrphansCommand(), [ $this->tree->root ]);
		self::assertSame(0, $rc);
		self::assertSame("check-option-write-orphans: 0 orphans.\n", $out);
	}

	public function testConstantsResolveAndWriteOnlyKeysAreListedSorted(): void
	{
		$this->tree = new PluginTree('plathix');
		$this->tree->put('src/Keys.php', "<?php\nclass Keys { const A = 'plathix_a'; const B = 'plathix_b'; const C = self::A; }\nupdate_option( Keys::B, 1 );\nupdate_option( Keys::C, 1 );\nset_transient( 'plathix_tr', 1 );\n");
		[ $rc, , $err ] = CommandRunner::run(new OptionWriteOrphansCommand(), [ $this->tree->root ]);
		self::assertSame(1, $rc);
		self::assertSame("check-option-write-orphans: found 3 key(s) without a reader:\n  - plathix_a\n  - plathix_b\n  - plathix_tr\n", $err);
	}

	public function testIfChangedCountsAsWriterNotReader(): void
	{
		$this->tree = new PluginTree('plathix');
		$this->tree->put('src/A.php', "<?php\nOptionWrite::ifChanged( 'plathix_if', 1 );\n");
		[ $rc, , $err ] = CommandRunner::run(new OptionWriteOrphansCommand(), [ $this->tree->root ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('plathix_if', $err);
	}

	public function testAmbiguousConstantReferenceIsNotGreen(): void
	{
		$this->tree = new PluginTree('plathix');
		$this->tree->put('src/D.php', "<?php\nclass Dup { const Z = 'one'; const Z = 'two'; }\nupdate_option( Dup::Z, 1 );\n");
		[ $rc, , $err ] = CommandRunner::run(new OptionWriteOrphansCommand(), [ $this->tree->root ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('Dup::Z', $err);
	}

	public function testKnownWriteOnlyKeyOfProIsExemptButNotInFree(): void
	{
		$source = "<?php\nset_transient( 'plathix_license_last_error', 1 );\n";
		$this->tree = new PluginTree('plathix-pro');
		$this->tree->put('src/L.php', $source);
		[ $rc ] = CommandRunner::run(new OptionWriteOrphansCommand(), [ $this->tree->root ]);
		self::assertSame(0, $rc);
		$this->tree->remove();
		$this->tree = new PluginTree('plathix');
		$this->tree->put('src/L.php', $source);
		[ $rc ] = CommandRunner::run(new OptionWriteOrphansCommand(), [ $this->tree->root ]);
		self::assertSame(1, $rc);
	}

	public function testDirectoryWithoutPluginCannotBeCheckedHonestly(): void
	{
		$this->tree = new PluginTree('plathix');
		unlink($this->tree->root . '/plathix.php');
		[ $rc ] = CommandRunner::run(new OptionWriteOrphansCommand(), [ $this->tree->root ]);
		self::assertSame(2, $rc);
	}
}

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

	/**
	 * No key can be declared acceptable: the same orphans in an option, a site option and a transient are reported for any
	 * plugin, including keys once kept as exceptions and keys the product profile names as write-only.
	 */
	public function testOrphanIsReportedWhateverThePluginIs(): void
	{
		$source   = "<?php\nupdate_option( 'plathix_preset_onboarding', 1 );\nupdate_site_option( 'plathix_network_flag', 1 );\nset_transient( 'plathix_license_last_error', 1 );\n";
		$expected = "check-option-write-orphans: found 3 key(s) without a reader:\n  - plathix_license_last_error\n  - plathix_network_flag\n  - plathix_preset_onboarding\n";
		foreach ([ 'plathix', 'plathix-pro', 'another-plugin' ] as $i => $slug) {
			if ($i > 0) {
				$this->tree->remove();
			}
			$this->tree = new PluginTree($slug);
			$this->tree->put('src/W.php', $source);
			$profile = (array) json_decode((string) file_get_contents($this->tree->root . '/bin/product-profile.json'), true);
			$profile['known_write_only'] = [ 'plathix_preset_onboarding' => 'x', 'plathix_network_flag' => 'x', 'plathix_license_last_error' => 'x' ];
			$this->tree->put('bin/product-profile.json', (string) json_encode($profile));
			[ $rc, , $err ] = CommandRunner::run(new OptionWriteOrphansCommand(), [ $this->tree->root ]);
			self::assertSame(1, $rc, $slug);
			self::assertSame($expected, $err, $slug);
		}
	}

	/** No directory name hides a writer: whatever lies under the scanned directories is what ships and is checked. */
	public function testWriterInAnyDirectoryOfTheScannedSourceIsSeen(): void
	{
		$this->tree = new PluginTree('plathix');
		$this->tree->put('src/Modules/X/assets/__tests__/W.php', "<?php\nset_transient( 'plathix_in_tests_dir', 1 );\n");
		$this->tree->put('includes/vendor/V.php', "<?php\nupdate_site_option( 'plathix_in_vendor_dir', 1 );\n");
		$this->tree->put('src/node_modules/N.php', "<?php\nupdate_option( 'plathix_in_node_modules_dir', 1 );\n");
		[ $rc, , $err ] = CommandRunner::run(new OptionWriteOrphansCommand(), [ $this->tree->root ]);
		self::assertSame(1, $rc);
		self::assertSame("check-option-write-orphans: found 3 key(s) without a reader:\n  - plathix_in_node_modules_dir\n  - plathix_in_tests_dir\n  - plathix_in_vendor_dir\n", $err);
	}

	public function testDirectoryWithoutPluginCannotBeCheckedHonestly(): void
	{
		$this->tree = new PluginTree('plathix');
		unlink($this->tree->root . '/plathix.php');
		[ $rc ] = CommandRunner::run(new OptionWriteOrphansCommand(), [ $this->tree->root ]);
		self::assertSame(2, $rc);
	}
}

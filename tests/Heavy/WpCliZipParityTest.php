<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests\Heavy;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Tests\ProductTrees;
use Plathix\DevBin\Tests\TempTree;
use Plathix\DevBin\WpCliCommands\Resolver;
use Plathix\DevBin\WpCliCommands\ZipParity;

/**
 * Heavy suite: two real PRO ZIP builds. Run by `composer test:full` and in CI, not by the fast `composer test`.
 */
final class WpCliZipParityTest extends TestCase
{
	public function testCommandListFromSourceMatchesTheRealBuiltZip(): void
	{
		$pro    = ProductTrees::pro();
		$source = ( new Resolver() )->resolve($pro . '/src/Modules/Cli')['lines'];
		self::assertNotSame([], $source, 'src/Modules/Cli has no subcommands — nothing to prove');
		self::assertSame($source, ( new ZipParity() )->listFromBuiltZip($pro, ProductTrees::builtFree()));
	}

	public function testDisablingDocblockProtectionDivergesTheListsSoTheComparisonIsNotDead(): void
	{
		$pro    = ProductTrees::pro();
		$parity = new ZipParity();
		$copy   = sys_get_temp_dir() . '/plx-core-bin-copy-' . bin2hex(random_bytes(5));
		mkdir($copy, 0777, true);
		try {
			$parity->disableDocblockProtection($parity->copyCoreBin($pro, $copy));
			$fromSource = ( new Resolver() )->resolve($pro . '/src/Modules/Cli')['lines'];
			$fromZip    = $parity->listFromBuiltZip($pro, ProductTrees::builtFree(), $copy);
			self::assertNotSame($fromSource, $fromZip, 'the mutation did not change the list — the self-check is dead');
		} finally {
			TempTree::remove($copy);
		}
	}
}

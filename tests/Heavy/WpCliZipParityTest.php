<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests\Heavy;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Tests\ProductTrees;
use Plathix\DevBin\Tests\TempTree;
use Plathix\DevBin\WpCliCommands\Resolver;
use Plathix\DevBin\WpCliCommands\ZipParity;

/**
 * Тяжёлый набор: две настоящие сборки ZIP PRO. Запускается командой `composer test:full` и в CI, не в быстром `composer test`.
 */
final class WpCliZipParityTest extends TestCase
{
	public function testCommandListFromSourceMatchesTheRealBuiltZip(): void
	{
		$pro    = ProductTrees::pro();
		$source = ( new Resolver() )->resolve($pro . '/src/Modules/Cli')['lines'];
		self::assertNotSame([], $source, 'в src/Modules/Cli нет подкоманд — доказывать нечего');
		self::assertSame($source, ( new ZipParity() )->listFromBuiltZip($pro, ProductTrees::free()));
	}

	public function testDisablingDocblockProtectionDivergesTheListsSoTheComparisonIsNotDead(): void
	{
		$pro    = ProductTrees::pro();
		$parity = new ZipParity();
		$copy   = sys_get_temp_dir() . '/plx-zip-copy-' . bin2hex(random_bytes(5));
		try {
			$parity->copyRepo($pro, $copy);
			$parity->disableDocblockProtection($copy);
			$fromSource = ( new Resolver() )->resolve($copy . '/src/Modules/Cli')['lines'];
			$fromZip    = $parity->listFromBuiltZip($copy, ProductTrees::free());
			self::assertNotSame($fromSource, $fromZip, 'мутация не изменила список — самопроверка мертва');
		} finally {
			TempTree::remove($copy);
		}
	}
}

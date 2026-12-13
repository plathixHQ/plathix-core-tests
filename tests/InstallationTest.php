<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Support\Installation;

/**
 * The commands find PHPUnit, nikic/php-parser, Peast and Patchwork in the installation they run
 * from — composer's own answer — never in the vendor/ of the repository they check.
 */
final class InstallationTest extends TestCase
{
	public function testAPackageIsFoundWhereThisInstallationKeepsIt(): void
	{
		$path = Installation::path('phpunit/phpunit');

		self::assertFileExists($path . '/phpunit');
		self::assertSame($path . '/phpunit', Installation::phpunit());
		self::assertStringStartsWith(dirname(Installation::autoload()) . '/', $path . '/');
	}

	public function testTheAutoloaderIsThisInstallations(): void
	{
		self::assertFileExists(Installation::autoload());
		self::assertSame(realpath(dirname(__DIR__) . '/vendor/autoload.php'), realpath(Installation::autoload()));
	}

	public function testAPackageNotInThisInstallationIsNoDep(): void
	{
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('NO_DEP');
		Installation::path('plathixhq/no-such-package');
	}
}

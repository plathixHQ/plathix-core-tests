<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

use Composer\InstalledVersions;

/**
 * Where a package lives in the installation these commands run from. The commands are a development tool: they are
 * installed next to PHPUnit, nikic/php-parser, Peast and Patchwork — in the product's tool installation (Plathix
 * keeps one, apart from the plugin's own vendor/) or in this repository's own vendor/ — never necessarily in the
 * vendor/ of the repository they check. Composer's runtime API answers from the installation that autoloaded
 * this class, so no path is assumed.
 */
final class Installation
{
	/** @throws \RuntimeException when the package is not part of this installation (NO_DEP) */
	public static function path(string $package): string
	{
		$path = InstalledVersions::isInstalled($package) ? InstalledVersions::getInstallPath($package) : null;
		if (null === $path || ! is_dir($path)) {
			throw new \RuntimeException("{$package} is not installed next to plathix-core-tests (NO_DEP)");
		}

		return (string) realpath($path);
	}

	/** The composer autoloader of this installation (vendor/autoload.php next to composer/InstalledVersions.php). */
	public static function autoload(): string
	{
		$file = (string) ( new \ReflectionClass(InstalledVersions::class) )->getFileName();

		return dirname($file, 2) . '/autoload.php';
	}

	/** The PHPUnit entry script of this installation. */
	public static function phpunit(): string
	{
		return self::path('phpunit/phpunit') . '/phpunit';
	}
}

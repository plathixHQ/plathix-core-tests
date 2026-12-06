<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/**
 * Scripts for the `core-bin` package (build and release, JS on node). The package is included in the product as an npm dev dependency under the name
 * `plathix-core-bin`; it is searched for here via the CORE_BIN variable, then in the product's `node_modules/plathix-core-bin` (the version
 * pinned by the product), then next to this repository (`../core-bin`, developer layout). The only place
 * where this lookup is defined.
 */
final class CoreBin
{
	private const PACKAGE = 'plathix-core-bin';

	/** @throws \RuntimeException package not found */
	public static function script(string $name, ?string $productRoot = null): string
	{
		$candidates = [ (string) getenv('CORE_BIN') ];
		if ($productRoot !== null) {
			$candidates[] = rtrim($productRoot, '/') . '/node_modules/' . self::PACKAGE;
		}
		$candidates[] = dirname(__DIR__, 3) . '/core-bin';
		foreach ($candidates as $dir) {
			if ($dir !== '' && is_file($dir . '/package.json')) {
				return $dir . '/bin/' . $name . '.js';
			}
		}
		throw new \RuntimeException('core-bin package not found (CORE_BIN, <product>/node_modules/' . self::PACKAGE . ', ../core-bin)');
	}
}

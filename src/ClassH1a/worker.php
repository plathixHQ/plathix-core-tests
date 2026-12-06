<?php

declare(strict_types=1);

/**
 * H1a class worker: reads the PRO-to-Free dependency manifest and prints members missing from Free.
 * A separate process is needed because the manifest declares a class with a fixed name—the second run in the same
 * process would not redefine it. Free classes are loaded on demand from `$argv[2]` (layout matching the real
 * psr-4 PRO: `Plathix\*` → `src/*` Free); WordPress and PRO are not loaded in full.
 *
 * @var list<string> $argv
 */

$manifestPath = $argv[1];
$freeSrcDir   = $argv[2];

spl_autoload_register(
	static function ( string $class ) use ( $freeSrcDir ): void {
		if ( ! str_starts_with( $class, 'Plathix\\' ) ) {
			return;
		}
		$path = $freeSrcDir . '/' . str_replace( '\\', '/', substr( $class, strlen( 'Plathix\\' ) ) ) . '.php';
		if ( is_file( $path ) ) {
			require $path;
		}
	}
);

require $manifestPath;

$missing = [];
// The class is declared by the manifest from `$argv[1]` at runtime, so static analysis cannot see it.
$dependencies = constant( '\PlathixPro\DevContracts\FreeDependencyManifest::DEPENDENCIES' );
foreach ( (array) $dependencies as $fqcn => $members ) {
	if ( ! class_exists( $fqcn ) && ! interface_exists( $fqcn ) && ! trait_exists( $fqcn ) ) {
		$missing[] = $fqcn . '::*';
		continue;
	}
	foreach ( (array) $members as $member ) {
		if ( $member === '' || $member === 'class' || $member === '__construct' ) {
			continue;
		}
		if ( ! method_exists( $fqcn, $member ) && ! property_exists( $fqcn, $member ) && ! defined( "{$fqcn}::{$member}" ) ) {
			$missing[] = "{$fqcn}::{$member}";
		}
	}
}

foreach ( $missing as $item ) {
	echo $item, PHP_EOL;
}
exit( $missing === [] ? 0 : 1 );

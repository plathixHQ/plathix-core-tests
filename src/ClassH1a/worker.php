<?php

declare(strict_types=1);

/**
 * Рабочий процесс класса H1a: читает манифест зависимостей PRO от Free и печатает отсутствующие во Free
 * члены. Свой процесс нужен потому, что манифест объявляет класс с фиксированным именем — второй прогон в том же
 * процессе его не переопределит. Классы Free грузятся по требованию из `$argv[2]` (раскладка как у реального
 * psr-4 PRO: `Plathix\*` → `src/*` Free); WordPress и PRO целиком не грузятся.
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
// Класс объявляется манифестом из `$argv[1]` в момент запуска, статический анализ его не видит.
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

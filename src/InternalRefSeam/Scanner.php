<?php
/**
 * Walks PHP files and reports lines whose internal reference tag leaves a ragged comment.
 *
 * @package Plathix\DevBin
 */

declare(strict_types=1);

namespace Plathix\DevBin\InternalRefSeam;

final class Scanner {

	/** Directory name fragments that are never scanned inside any given path. */
	private const EXCLUDE_DIRS = array( 'PhpstanRules', 'DevContracts', '__tests__', 'node_modules', 'vendor' );

	private const MARKER = '@internal' . '-ref(';

	public function __construct( private readonly SeamClassifier $classifier = new SeamClassifier() ) {
	}

	/**
	 * @param list<string> $paths Files (.php) or directories (scanned recursively for *.php).
	 */
	public function scan( array $paths ): Report {
		$total  = 0;
		$counts = array();
		$rows   = array();

		foreach ( $this->targets( $paths ) as $file ) {
			$content = @file_get_contents( $file );
			if ( false === $content || ! mb_check_encoding( $content, 'UTF-8' ) ) {
				continue;
			}

			foreach ( explode( "\n", $content ) as $index => $line ) {
				if ( ! str_contains( $line, self::MARKER ) ) {
					continue;
				}
				++$total;
				$found = $this->classifier->classify( $line );
				if ( null === $found ) {
					continue;
				}
				list( $class, $result ) = $found;
				$counts[ $class ]       = ( $counts[ $class ] ?? 0 ) + 1;
				$rows[]                 = $file . ':' . ( $index + 1 ) . "\t" . $class . "\t" . mb_substr( $result, 0, 120 );
			}
		}

		return new Report( $total, $counts, $rows );
	}

	/**
	 * @param list<string> $paths
	 * @return \Generator<int, string>
	 */
	private function targets( array $paths ): \Generator {
		foreach ( $paths as $path ) {
			if ( is_file( $path ) ) {
				if ( str_ends_with( $path, '.php' ) ) {
					yield $path;
				}
				continue;
			}
			if ( is_dir( $path ) ) {
				yield from $this->walk( $path );
			}
		}
	}

	/**
	 * @return \Generator<int, string>
	 */
	private function walk( string $dir ): \Generator {
		foreach ( self::EXCLUDE_DIRS as $fragment ) {
			if ( str_contains( $dir, $fragment ) ) {
				return;
			}
		}

		$entries = @scandir( $dir );
		if ( false === $entries ) {
			return;
		}

		$files = array();
		$dirs  = array();
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$full = str_ends_with( $dir, '/' ) ? $dir . $entry : $dir . '/' . $entry;
			if ( is_dir( $full ) ) {
				$dirs[] = $full;
			} elseif ( str_ends_with( $entry, '.php' ) ) {
				$files[] = $full;
			}
		}

		yield from $files;
		foreach ( $dirs as $child ) {
			yield from $this->walk( $child );
		}
	}
}

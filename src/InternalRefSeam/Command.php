<?php
/**
 * Command-line entry point of the seam check.
 *
 * @package Plathix\DevBin
 */

declare(strict_types=1);

namespace Plathix\DevBin\InternalRefSeam;

final class Command {

	/**
	 * Exit codes: 0 no defects, 1 at least one defect, 2 usage error.
	 *
	 * @param list<string> $paths  Paths given on the command line.
	 * @param resource     $stdout Stream receiving one line per defect.
	 * @param resource     $stderr Stream receiving the summary and usage text.
	 */
	public function run( array $paths, $stdout, $stderr ): int {
		if ( array() === $paths ) {
			fwrite( $stderr, "Usage: check-internal-ref-seam <path> [<path> ...]\n" );
			return 2;
		}

		$report = ( new Scanner() )->scan( $paths );

		foreach ( $report->rows as $row ) {
			fwrite( $stdout, $row . "\n" );
		}

		$counts = $report->counts;
		// Stable sort by descending count: equal counts keep the order in which classes were first seen.
		$order = array_keys( $counts );
		usort(
			$order,
			static fn ( string $a, string $b ): int => $counts[ $b ] <=> $counts[ $a ]
		);

		fwrite( $stderr, "\n" );
		fwrite( $stderr, 'lines with the tag:   ' . $report->total . "\n" );
		foreach ( $order as $class ) {
			fwrite( $stderr, '  ' . $class . ': ' . $counts[ $class ] . "\n" );
		}
		fwrite( $stderr, 'need fixing:       ' . $report->defects() . "\n" );
		fwrite( $stderr, 'already intact:    ' . ( $report->total - $report->defects() ) . "\n" );

		return $report->defects() > 0 ? 1 : 0;
	}
}

<?php
/**
 * Result of one scan.
 *
 * @package Plathix\DevBin
 */

declare(strict_types=1);

namespace Plathix\DevBin\InternalRefSeam;

final class Report {

	/**
	 * @param array<string, int> $counts Defects per class, in the order they were first seen.
	 * @param list<string>       $rows   One tab-separated line per defect.
	 */
	public function __construct(
		public readonly int $total,
		public readonly array $counts,
		public readonly array $rows
	) {
	}

	public function defects(): int {
		return array_sum( $this->counts );
	}
}

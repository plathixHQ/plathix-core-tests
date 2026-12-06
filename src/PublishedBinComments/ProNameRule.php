<?php

declare(strict_types=1);

namespace Plathix\DevBin\PublishedBinComments;

/**
 * The rule "a comment does not name PRO by name". The single owner is this class: Free has no scanner of its own
 * for comments any more (the publication sanitizer cuts comments), so the gate does not read the Free tree.
 */
final class ProNameRule
{
	/** Spellings of the name (key → regular expression). */
	public const SHAPES = [
		'word'       => '/\bpro\b/i',
		'underscore' => '/(?<![A-Za-z])pro(?=[_0-9])|(?<=[_0-9])pro(?![A-Za-z])/i',
		'camel'      => '/PRO(?=[A-Z][a-z])|(?<![A-Za-z])Pro(?=[A-Z])|(?<=[a-z])Pro(?![a-z])/',
		'cyrillic'   => '/(?<![\p{L}\p{N}_])\x{041F}\x{0420}\x{041E}(?![\p{L}\p{N}_])/u',
	];

	/** Fragments cut from a comment line before the check. */
	public const ALLOWLIST = [
		'/PL' . 'X-[A-Za-z0-9-]+/',
		'/\b(?:FileBird|Elementor) Pro\b/',
	];

	/** The comment line names PRO (after the allowed fragments are cut). */
	public function violates(string $line): bool
	{
		$probe = $line;
		foreach (self::ALLOWLIST as $pattern) {
			$probe = (string) preg_replace($pattern, '', $probe);
		}
		foreach (self::SHAPES as $shape) {
			if (preg_match($shape, $probe) === 1) {
				return true;
			}
		}
		return false;
	}
}

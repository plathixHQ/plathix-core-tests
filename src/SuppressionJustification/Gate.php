<?php

declare(strict_types=1);

namespace Plathix\DevBin\SuppressionJustification;

/**
 * Every new phpcs suppression in added diff lines carries a reason after ` -- `. The directive is matched,
 * not the line: the tail is truncated at `?>` and the end of the block comment after the directive position, and each occurrence is scanned.
 * Legacy `@codingStandardsIgnore*` forms have no reason field — the form is unconditionally forbidden.
 */
final class Gate
{
	/** An added line resembles a comment with a suppression directive. */
	public const LINE_PATTERN = '/(\/\/|#|\/\*|\*)[ \t\r\n\f\v]*(@?phpcs:(ignore|disable)|@codingStandardsIgnore)/';

	public const LEGACY_PATTERN = '/^@codingStandardsIgnore(File|Start|End|Line)\b/i';

	public const ENABLE_PATTERN = '/^@?phpcs:enable\b/i';

	public const DIRECTIVE_PATTERN = '/^@?phpcs:(ignorefile|ignore|disable)(\s|$)/i';

	public const JUSTIFIED_PATTERN = '/^@?phpcs:(ignorefile|ignore|disable)(\s+[A-Za-z0-9_.,]+(\s*,\s*[A-Za-z0-9_.,]+)*)?\s+--\s+\S/i';

	/**
	 * @param  string $diff Combined unified diff with `-U0`
	 * @return array{suppressions:list<string>,legacy:list<string>} Lines in the form “file: text” without justification
	 */
	public function check(string $diff): array
	{
		$suppressions = [];
		$legacy       = [];
		foreach ($this->addedLines($diff) as [ $file, $line ]) {
			if (preg_match(self::LINE_PATTERN, $line) !== 1) {
				continue;
			}
			$added = (string) preg_replace([ '/^\+/', '/\?>.*$/', '#\*/.*$#' ], '', $line);
			$shown = (string) preg_replace('/^\+\s*/', '', $line);
			foreach (explode("\n", (string) preg_replace('/(@?phpcs:|@codingStandardsIgnore)/', "\n$1", $added)) as $fragment) {
				if ($fragment === '') {
					continue;
				}
				if (preg_match(self::LEGACY_PATTERN, $fragment) === 1) {
					$legacy[] = $file . ' (legacy directive forbidden, replace with phpcs:ignore): ' . $shown;
					continue;
				}
				if (preg_match(self::ENABLE_PATTERN, $fragment) === 1) {
					continue;
				}
				if (preg_match(self::DIRECTIVE_PATTERN, $fragment) === 1 && preg_match(self::JUSTIFIED_PATTERN, $fragment) !== 1) {
					$suppressions[] = $file . ': ' . $shown;
				}
			}
		}
		return [ 'suppressions' => $suppressions, 'legacy' => $legacy ];
	}

	/**
	 * @return list<array{0:string,1:string}> A `.php` file and an added line including the plus sign
	 */
	private function addedLines(string $diff): array
	{
		$rows = [];
		$file = null;
		foreach (explode("\n", $diff) as $line) {
			if (str_starts_with($line, '+++ ')) {
				$path = substr($line, 4);
				$file = str_starts_with($path, 'b/') && str_ends_with($path, '.php') ? substr($path, 2) : null;
				continue;
			}
			if ($file !== null && str_starts_with($line, '+')) {
				$rows[] = [ $file, $line ];
			}
		}
		return $rows;
	}
}

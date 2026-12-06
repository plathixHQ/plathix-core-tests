<?php

declare(strict_types=1);

namespace Plathix\DevBin\NearDuplicates;

use Plathix\DevBin\Runnable;

/**
 * CLI `check-near-duplicates <Canon root> --pairs <N> [--exclude-form]` (replaces `check_near_duplicates.py`): a report of pairs
 * of files `standards|skills|loops/*.md` with N or more common "sentences" (a non-empty line after whitespace normalisation,
 * compared exactly). With `--exclude-form` the form is dropped before comparing: the Document Contract section, headings, code fences,
 * table separators, navigation links and list lead-in words; otherwise any two documents would "duplicate" each other by form.
 * Exit: 0 the report was built (findings do not block); 2 no Canon root or bad arguments.
 */
final class Command implements Runnable
{
	private const SCAN_DIRS = [ 'standards', 'skills', 'loops' ];

	private const FORM_PATTERNS = [
		'/^---$|^```|^\x{0421}\x{043C}\. preamble\.md|^#+\s|^(Do not use it when|Use this workflow when|Minimum required reads(\/policies)?|Final output must contain|Leave a concrete record):$|^\|-+\|/u',
		'/^date: |^status: |^purpose: >$|^usage: >$/u',
		'/^- \[(\.\.\/preamble\.md|[A-Za-z0-9_-]+\.md)\]\(\.\.\/(standards|preamble)/u',
		'/^(Examples|Rules|Check|Goal|Prefer|Typical triggers|Use it for):$|^decision: (\.\.\.|in-scope \/ excluded)$|^evidence: \.\.\.$|^Source of Truth Record$/u',
	];

	public function run(array $args, $out, $err): int
	{
		$root        = null;
		$pairs       = null;
		$excludeForm = false;
		while ($args !== []) {
			$arg = array_shift($args);
			if ($arg === '--pairs') {
				$pairs = $args === [] ? '' : array_shift($args);
			} elseif ($arg === '--exclude-form') {
				$excludeForm = true;
			} elseif (str_starts_with($arg, '-') || $root !== null) {
				fwrite($err, "check-near-duplicates: unknown argument '{$arg}'\n");
				return 2;
			} else {
				$root = rtrim($arg, '/');
			}
		}
		if ($root === null || $pairs === null || preg_match('/^[0-9]+$/', $pairs) !== 1) {
			fwrite($err, "Usage: check-near-duplicates <Canon root> --pairs <N> [--exclude-form]\n");
			return 2;
		}
		foreach (self::SCAN_DIRS as $dir) {
			if (! is_dir($root . '/' . $dir)) {
				fwrite($err, "check-near-duplicates: {$root} is not a Canon root (standards/, skills/, loops/ are required)\n");
				return 2;
			}
		}
		$found = $this->findPairs($root, (int) $pairs, $excludeForm);
		foreach ($found as [ $first, $second, $common ]) {
			fwrite($out, "PAIR: {$first} <-> {$second}: {$common} common sentences\n");
		}
		fwrite($out, "\ncheck-near-duplicates: " . count($found) . " pair(s) with >= {$pairs} common sentences (--exclude-form=" . ( $excludeForm ? 1 : 0 ) . ", report-only).\n");
		return 0;
	}

	/** @return list<array{0:string,1:string,2:int}> */
	private function findPairs(string $root, int $pairs, bool $excludeForm): array
	{
		$files = [];
		foreach (self::SCAN_DIRS as $dir) {
			foreach (scandir($root . '/' . $dir) ?: [] as $name) {
				$path = $root . '/' . $dir . '/' . $name;
				if (str_ends_with($name, '.md') && is_file($path) && ! is_link($path)) {
					$files[] = $dir . '/' . $name;
				}
			}
		}
		sort($files, SORT_STRING);
		$sets = [];
		foreach ($files as $name) {
			$sets[ $name ] = $this->lines((string) file_get_contents($root . '/' . $name), $excludeForm);
		}
		$found = [];
		foreach ($files as $i => $first) {
			foreach (array_slice($files, $i + 1) as $second) {
				$common = count(array_intersect_key($sets[ $first ], $sets[ $second ]));
				if ($common >= $pairs) {
					$found[] = [ $first, $second, $common ];
				}
			}
		}
		return $found;
	}

	/** @return array<string,true> non-empty normalized lines (keys) */
	private function lines(string $text, bool $excludeForm): array
	{
		$lines = explode("\n", $text);
		if (str_ends_with($text, "\n")) {
			array_pop($lines);
		}
		if ($excludeForm) {
			$kept   = [];
			$inside = false;
			foreach ($lines as $line) {
				if (preg_match('/^## Document Contract\s*$/u', $line) === 1) {
					$inside = true;
					continue;
				}
				if ($inside && preg_match('/^#+\s/u', $line) === 1) {
					$inside = false;
				}
				if (! $inside && ! $this->isForm($line)) {
					$kept[] = $line;
				}
			}
			$lines = $kept;
		}
		$set = [];
		foreach ($lines as $line) {
			$norm = trim((string) preg_replace('/\s+/u', ' ', trim($line)));
			if ($norm !== '') {
				$set[ $norm ] = true;
			}
		}
		return $set;
	}

	private function isForm(string $line): bool
	{
		foreach (self::FORM_PATTERNS as $pattern) {
			if (preg_match($pattern, $line) === 1) {
				return true;
			}
		}
		return false;
	}
}

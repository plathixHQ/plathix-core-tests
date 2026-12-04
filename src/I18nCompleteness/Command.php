<?php

declare(strict_types=1);

namespace Plathix\DevBin\I18nCompleteness;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\PoCatalog;

/**
 * Translation completeness gate: `check-i18n-completeness [--report-stale-baseline|--list-new] <file.po> <baseline>`.
 *
 * An untranslated string is an entry without a translation (an empty first form) or a plural with partially
 * empty forms; such strings are allowed only in the baseline. Modes: check (by default — new strings outside
 * the baseline and “glued” translations), `--report-stale-baseline` (baseline strings already translated),
 * `--list-new` (print new strings, exit 0).
 *
 * Exit: 0 — clean; 1 — findings; 2 — cannot run reliably (missing file, invalid arguments, plural
 * entries without `nplurals` in the header — form completeness cannot be determined).
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		$mode = 'check';
		if (isset($args[0]) && ( $args[0] === '--report-stale-baseline' || $args[0] === '--list-new' )) {
			$mode = substr(array_shift($args), 2);
		}
		if (count($args) !== 2) {
			fwrite($err, "Usage:\n  check-i18n-completeness <po-file> <baseline-file>\n  check-i18n-completeness --report-stale-baseline <po-file> <baseline-file>\n  check-i18n-completeness --list-new <po-file> <baseline-file>\n");
			return 2;
		}
		[ $poFile, $baselineFile ] = $args;
		$text = is_file($poFile) ? file_get_contents($poFile) : false;
		if ($text === false) {
			fwrite($err, "check-i18n-completeness: PO file not found: {$poFile}\n");
			return 2;
		}
		$catalog = PoCatalog::parse($text);
		if ($catalog->nplurals() === null && $catalog->hasPlural()) {
			fwrite($err, "check-i18n-completeness: the .po has plural entries but no Plural-Forms/nplurals header — form completeness cannot be determined.\n");
			return 2;
		}
		$untranslated = $this->untranslated($catalog);
		$baseline     = $this->baseline($baselineFile);

		if ($mode === 'report-stale-baseline') {
			$stale = array_values(array_filter($baseline, static fn (string $l): bool => ! in_array($l, $untranslated, true)));
			if ($stale === []) {
				return 0;
			}
			fwrite($err, 'check-i18n-completeness: baseline contains ' . count($stale) . " line(s) already translated; remove them from {$baselineFile}:\n" . implode("\n", $stale) . "\n");
			return 1;
		}

		$new = array_values(array_filter($untranslated, static fn (string $l): bool => ! in_array($l, $baseline, true)));
		if ($mode === 'list-new') {
			foreach ($new as $line) {
				fwrite($out, $line . "\n");
			}
			return 0;
		}

		$glued = $this->glued($catalog);
		if ($glued !== []) {
			fwrite($err, "check-i18n-completeness: GLUED translations (two variants in one msgstr):\n");
			foreach ($glued as $id) {
				fwrite($err, '  msgid: ' . mb_substr($id, 0, 100) . "\n");
			}
			return 1;
		}
		if ($new !== []) {
			fwrite($err, "check-i18n-completeness: NEW untranslated strings (absent from baseline {$baselineFile}):\n" . implode("\n", $new) . "\n");
			return 1;
		}
		return 0;
	}

	/** @return list<string> */
	private function untranslated(PoCatalog $catalog): array
	{
		$n      = $catalog->nplurals() ?? 1;
		$result = [];
		foreach ($catalog->entries as $e) {
			if ($e['id'] === '') {
				continue;
			}
			if (( $e['str'][0] ?? '' ) === '') {
				$result[] = $e['id'];
			}
		}
		foreach ($catalog->entries as $e) {
			if ($e['plural'] === null || $e['id'] === '') {
				continue;
			}
			$empty = 0;
			for ($i = 0; $i < $n; $i++) {
				$empty += ( $e['str'][ $i ] ?? '' ) === '' ? 1 : 0;
			}
			if ($empty > 0 && $empty < $n) {
				$result[] = $e['id'];
			}
		}
		return $result;
	}

	/** @return list<string> */
	private function baseline(string $file): array
	{
		$text = is_file($file) ? file_get_contents($file) : false;
		if ($text === false) {
			return [];
		}
		$lines = [];
		foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $line) {
			if (preg_match('/^\s*(#.*)?$/', $line) !== 1) {
				$lines[] = $line;
			}
		}
		return $lines;
	}

	/**
	 * A translation with two variants glued together: a period between letters followed by an uppercase letter
	 * (the word on the left is at least two letters long), or the first seven characters repeated in the second
	 * third of the string.
	 *
	 * @return list<string> msgid values of matching entries
	 */
	private function glued(PoCatalog $catalog): array
	{
		$bad = [];
		foreach ($catalog->entries as $e) {
			if ($e['plural'] !== null || ! isset($e['str'][0])) {
				continue;
			}
			if ($this->isGlued($e['str'][0])) {
				$bad[] = $e['id'];
			}
		}
		return $bad;
	}

	private function isGlued(string $s): bool
	{
		if (preg_match_all('/(?<=\p{L})\.(?=\p{L})/u', $s, $matches, PREG_OFFSET_CAPTURE) > 0) {
			foreach ($matches[0] as [ , $byteOffset ]) {
				$after = mb_substr(substr($s, $byteOffset + 1), 0, 1);
				if ($after === '' || mb_strtoupper($after) !== $after || mb_strtolower($after) === $after) {
					continue;
				}
				if (preg_match('/\p{L}+$/u', substr($s, 0, $byteOffset), $word) === 1 && mb_strlen($word[0]) >= 2) {
					return true;
				}
			}
		}
		$len = mb_strlen($s);
		for ($c = intdiv($len, 3); $c < intdiv(2 * $len, 3); $c++) {
			if ($len - $c > 10 && mb_substr($s, 0, 7) === mb_substr($s, $c, 7)) {
				return true;
			}
		}
		return false;
	}
}

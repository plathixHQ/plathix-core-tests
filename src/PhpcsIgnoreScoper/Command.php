<?php

declare(strict_types=1);

namespace Plathix\DevBin\PhpcsIgnoreScoper;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Reprint;
use Plathix\DevBin\Support\TreeFiles;

/**
 * Gate "`phpcs:ignore` survives scoper": `verify-phpcs-ignore-scoper-safety <root> --fast [files...]` or `--full`.
 *
 * php-scoper reprints code through the AST and loses or shifts an end-of-line comment, while phpcs suppression is
 * tied to the line. `--fast`: there is no `// phpcs:ignore` on a line with code in `src/` (or in the listed files;
 * a separate line before the statement and `<?php // phpcs:ignore` are allowed). `--full`: every `phpcs:ignore` in
 * `src/` is present after reprinting through php-scoper (the line count did not decrease) and remains tied to the same
 * code. Applies only to a repository with `scoper.inc.php` (otherwise skipped, code 0). Exit: 0 — clean or not
 * applicable; 1 — findings; 2 — cannot verify reliably (arguments; for `--full`, php-scoper, vendor/enshrined, or git
 * is missing).
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) < 2 || ! in_array($args[1], [ '--fast', '--full' ], true)) {
			fwrite($err, "PHPCS-IGNORE-SCOPER-SAFETY FAIL: usage: verify-phpcs-ignore-scoper-safety <root> --fast [files...] | --full\n");
			return 2;
		}
		$root = rtrim($args[0], '/');
		$mode = $args[1];
		if (! is_file($root . '/scoper.inc.php')) {
			fwrite($out, "SKIPPED (phpcs-ignore-scoper-safety): {$root}/scoper.inc.php does not exist — the gate applies only to a repository with scoper isolation.\n");
			return 0;
		}
		return $mode === '--fast' ? $this->fast($root, array_slice($args, 2), $out, $err) : $this->full($root, $out, $err);
	}

	/**
	 * @param list<string> $files
	 * @param resource     $out
	 * @param resource     $err
	 */
	private function fast(string $root, array $files, $out, $err): int
	{
		if ($files === []) {
			$files = array_map(static fn (string $rel): string => $root . '/src/' . $rel, array_filter(TreeFiles::listAll($root . '/src'), static fn (string $rel): bool => str_ends_with($rel, '.php')));
		}
		$report = [];
		foreach ($files as $file) {
			if (! is_file($file) || ! str_ends_with($file, '.php')) {
				continue;
			}
			foreach (explode("\n", (string) file_get_contents($file)) as $n => $line) {
				if (preg_match('~^\s*[^/\s].*//\s*phpcs:ignore~', $line) === 1 && preg_match('~^\s*<\?php\s*//\s*phpcs:ignore~', $line) !== 1) {
					$report[] = "  {$file}:" . ( $n + 1 ) . ": {$line}";
				}
			}
		}
		if ($report !== []) {
			fwrite($err, "\nPHPCS-IGNORE-SCOPER-SAFETY FAIL: new trailing phpcs:ignore (on a line with code, not standalone) in src/ — php-scoper AST reprint loses or shifts this comment:\n" . implode("\n", $report) . "\n\nMove the comment to a separate line BEFORE the statement it suppresses.\n");
			return 1;
		}
		fwrite($out, 'PHPCS-IGNORE-SCOPER-SAFETY OK (--fast): no trailing phpcs:ignore found (' . count($files) . " files scanned).\n");
		return 0;
	}

	/**
	 * @param resource $out
	 * @param resource $err
	 */
	private function full(string $root, $out, $err): int
	{
		$work = sys_get_temp_dir() . '/plx-phpcsignore-' . bin2hex(random_bytes(5));
		try {
			mkdir($work, 0700);
			// Comments are not stripped: this checks what scoper itself loses and shifts.
			$expected = Reprint::expectedTree($root, $work, false);
			$reprint  = Reprint::scopedSrc($root, $expected, $work, false);
			$bad      = [];
			$before   = 0;
			$after    = 0;
			foreach (array_filter(TreeFiles::listAll($root . '/src'), static fn (string $rel): bool => str_ends_with($rel, '.php')) as $rel) {
				$srcLines = explode("\n", (string) file_get_contents($root . '/src/' . $rel));
				$beforeN  = $this->count($srcLines);
				$before  += $beforeN;
				if ($beforeN === 0) {
					continue;
				}
				$reFile  = $reprint . '/src/' . $rel;
				$reLines = is_file($reFile) ? explode("\n", (string) file_get_contents($reFile)) : [];
				$afterN  = $this->count($reLines);
				$after  += $afterN;
				if ($afterN < $beforeN) {
					$bad[] = "src/{$rel}: was {$beforeN}, became {$afterN} (lost " . ( $beforeN - $afterN ) . ')';
					continue;
				}
				$b = $this->anchors($srcLines);
				$a = $this->anchors($reLines);
				foreach ($b as $comment => $anchor) {
					if (! isset($a[ $comment ])) {
						continue;
					}
					if (! str_starts_with($a[ $comment ], $anchor) && ! str_starts_with($anchor, $a[ $comment ])) {
						$bad[] = "src/{$rel}: phpcs:ignore is tied to different code after reprint (was: '" . substr($anchor, 0, 60) . "', became: '" . substr($a[ $comment ], 0, 60) . "')";
					}
				}
			}
		} catch (\RuntimeException $e) {
			fwrite($err, 'PHPCS-IGNORE-SCOPER-SAFETY FAIL: ' . $e->getMessage() . "\n");
			return 2;
		} finally {
			TreeFiles::remove($work);
		}
		if ($bad !== []) {
			fwrite($err, "\nPHPCS-IGNORE-SCOPER-SAFETY FAIL (--full): php-scoper AST reprint loses or shifts phpcs:ignore (was {$before}, became {$after}):\n");
			foreach ($bad as $line) {
				fwrite($err, "  {$line}\n");
			}
			return 1;
		}
		fwrite($out, "PHPCS-IGNORE-SCOPER-SAFETY OK (--full): all phpcs:ignore in src/ survived scoper reprint without loss or a shift in their code bindings (was {$before}, became {$after}).\n");
		return 0;
	}

	/** @param list<string> $lines */
	private function count(array $lines): int
	{
		return count(array_filter($lines, static fn (string $l): bool => str_contains($l, 'phpcs:ignore')));
	}

	/** Binding as in the original: `comment` → code on the same line or on the next line of code (excluding blank lines and comments). */
	private function norm(string $s): string
	{
		$s = (string) preg_replace('/[ \t]+/', '', $s);
		while (preg_match('/\\\\[A-Za-z_][A-Za-z0-9_]*\\\\/', $s) === 1) {
			$s = (string) preg_replace('/\\\\[A-Za-z_][A-Za-z0-9_]*\\\\/', '\\', $s, 1);
		}
		return str_replace([ '\\', '(', ')' ], '', $s);
	}

	/**
	 * @param list<string> $lines
	 * @return array<string,string>
	 */
	private function anchors(array $lines): array
	{
		$map = [];
		$n   = count($lines);
		for ($i = 0; $i < $n; $i++) {
			$full = $lines[ $i ];
			if (preg_match('~//[ \t]*phpcs:(ignore|disable|enable)~', $full) !== 1) {
				continue;
			}
			$before  = $this->norm((string) preg_replace('~//.*$~', '', $full));
			$comment = trim((string) preg_replace('/[ \t]+/', ' ', (string) preg_replace('~^.*//[ \t]*~', '', $full)));
			if ($before !== '') {
				$anchor = $before;
			} else {
				$i++;
				$next = $lines[ $i ] ?? '';
				while ($i < $n && ( trim($next) === '' || preg_match('~^[ \t]*//~', $next) === 1 )) {
					$i++;
					$next = $lines[ $i ] ?? '';
				}
				$anchor = $this->norm($next);
			}
			if (str_contains($comment, 'phpcs:ignore') && ! str_contains($comment, 'phpcs:disable') && ! str_contains($comment, 'phpcs:enable')) {
				$map[ $comment ] = $anchor;
			}
		}
		return $map;
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\PhpcsIgnoreScoper;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Reprint;
use Plathix\DevBin\Support\TreeFiles;

/**
 * Гейт «`phpcs:ignore` переживает scoper»: `verify-phpcs-ignore-scoper-safety <корень> --fast [файлы...]` или `--full`.
 *
 * php-scoper перепечатывает код через AST и теряет или сдвигает комментарий в конце строки кода, а подавление phpcs
 * привязано к строке. `--fast`: в `src/` (или в перечисленных файлах) нет `// phpcs:ignore` на строке с кодом (допустимы
 * отдельная строка перед оператором и `<?php // phpcs:ignore`). `--full`: каждый `phpcs:ignore` файлов `src/` есть и после
 * репринта через php-scoper (число строк не уменьшилось) и привязан к тому же коду. Применимо только к репозиторию со
 * `scoper.inc.php` (иначе пропуск, код 0). Выход: 0 — чисто или неприменимо; 1 — находки; 2 — честно проверить нельзя
 * (аргументы; для `--full` нет php-scoper, vendor/enshrined, git).
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) < 2 || ! in_array($args[1], [ '--fast', '--full' ], true)) {
			fwrite($err, "PHPCS-IGNORE-SCOPER-SAFETY FAIL: usage: verify-phpcs-ignore-scoper-safety <корень> --fast [файлы...] | --full\n");
			return 2;
		}
		$root = rtrim($args[0], '/');
		$mode = $args[1];
		if (! is_file($root . '/scoper.inc.php')) {
			fwrite($out, "SKIPPED (phpcs-ignore-scoper-safety): {$root}/scoper.inc.php не существует — гейт применим только к репозиторию со scoper-изоляцией.\n");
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
			fwrite($err, "\nPHPCS-IGNORE-SCOPER-SAFETY FAIL: новый trailing phpcs:ignore (на строке кода, не standalone) в src/ — php-scoper AST-репринт теряет или сдвигает такой комментарий:\n" . implode("\n", $report) . "\n\nПеренеси комментарий на отдельную строку ПЕРЕД statement, который он подавляет.\n");
			return 1;
		}
		fwrite($out, 'PHPCS-IGNORE-SCOPER-SAFETY OK (--fast): trailing phpcs:ignore не найден (' . count($files) . " файлов просканировано).\n");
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
			// Комментарии не вырезаются: проверяется, что теряет и сдвигает сам scoper.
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
					$bad[] = "src/{$rel}: было {$beforeN}, стало {$afterN} (потеряно " . ( $beforeN - $afterN ) . ')';
					continue;
				}
				$b = $this->anchors($srcLines);
				$a = $this->anchors($reLines);
				foreach ($b as $comment => $anchor) {
					if (! isset($a[ $comment ])) {
						continue;
					}
					if (! str_starts_with($a[ $comment ], $anchor) && ! str_starts_with($anchor, $a[ $comment ])) {
						$bad[] = "src/{$rel}: phpcs:ignore привязан к другому коду после репринта (было: '" . substr($anchor, 0, 60) . "', стало: '" . substr($a[ $comment ], 0, 60) . "')";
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
			fwrite($err, "\nPHPCS-IGNORE-SCOPER-SAFETY FAIL (--full): php-scoper AST-репринт теряет или сдвигает phpcs:ignore (было {$before}, стало {$after}):\n");
			foreach ($bad as $line) {
				fwrite($err, "  {$line}\n");
			}
			return 1;
		}
		fwrite($out, "PHPCS-IGNORE-SCOPER-SAFETY OK (--full): все phpcs:ignore в src/ пережили scoper-репринт без потерь и без смещения привязки к коду (было {$before}, стало {$after}).\n");
		return 0;
	}

	/** @param list<string> $lines */
	private function count(array $lines): int
	{
		return count(array_filter($lines, static fn (string $l): bool => str_contains($l, 'phpcs:ignore')));
	}

	/** Привязка как у оригинала: `комментарий` → код той же строки либо следующей строки кода (без пустых и комментариев). */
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

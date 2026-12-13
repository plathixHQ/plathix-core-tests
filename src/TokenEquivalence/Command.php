<?php

declare(strict_types=1);

namespace Plathix\DevBin\TokenEquivalence;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\CoreBin;
use Plathix\DevBin\Support\Process;
use Plathix\DevBin\Support\TreeFiles;
use Plathix\DevBin\Support\Installation;

/**
 * Proof that “stripping comments does not change code”: `verify-token-equivalence <repository root>`.
 *
 * Every `src/**.php` and `resources/css/**.css` file in the repository is passed through the `core-bin` stripper; the PHP,
 * HTML, and JS-zone token stream (when the Peast lexer is installed next to these commands), and for CSS — the text
 * without comments and whitespace, must remain the same. Any difference is a finding (the file and the first differing line).
 * The stripper can be replaced (via the constructor), allowing tests to prove that the check actually detects code corruption.
 * Exit codes: 0 — tokens preserved; 1 — differences found; 2 — cannot check honestly (no files, or the stripper failed).
 */
final class Command implements Runnable
{
	/** @var callable(string,string):int|null */
	private $stripper;

	/** @param callable(string,string):int|null $stripper (directory, autoloader path) → exit code; by default, the `core-bin` command */
	public function __construct(?callable $stripper = null)
	{
		$this->stripper = $stripper;
	}

	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 1 || ! is_dir($args[0])) {
			fwrite($err, "Usage: verify-token-equivalence <repository root>\n");
			return 2;
		}
		$root     = rtrim($args[0], '/');
		// The Peast lexer comes from the installation this command runs from, not the checked repository:
		// the stripper gets that installation's autoloader.
		$autoload = Installation::autoload();
		$lexer    = class_exists(\Peast\Peast::class);
		$work = sys_get_temp_dir() . '/plx-tokeq-' . bin2hex(random_bytes(5));
		try {
			$php = array_values(array_filter(TreeFiles::listAll($root . '/src'), static fn (string $r): bool => str_ends_with($r, '.php')));
			$css = array_values(array_filter(is_dir($root . '/resources/css') ? TreeFiles::listAll($root . '/resources/css') : [], static fn (string $r): bool => str_ends_with($r, '.css')));
			if ($php === []) {
				fwrite($err, "FAIL: no PHP files found under {$root}/src — nothing to prove.\n");
				return 2;
			}
			mkdir($work . '/src', 0700, true);
			mkdir($work . '/css', 0700, true);
			Process::run([ 'cp', '-a', $root . '/src/.', $work . '/src/' ]);
			if (is_dir($root . '/resources/css')) {
				Process::run([ 'cp', '-a', $root . '/resources/css/.', $work . '/css/' ]);
			}
			foreach ([ $work . '/src', $work . '/css' ] as $dir) {
				if ($this->strip($root, $dir, $autoload) !== 0) {
				fwrite($err, "verify-token-equivalence: comment stripper failed for {$dir}\n");
					return 2;
				}
			}
		} catch (\RuntimeException $e) {
			fwrite($err, 'verify-token-equivalence: ' . $e->getMessage() . "\n");
			return 2;
		} finally {
			// The directory is needed for the comparison below, so it is removed at the end.
		}
		$bad = [];
		foreach ($php as $rel) {
			$before = Filter::php((string) file_get_contents($root . '/src/' . $rel), $lexer);
			$after  = Filter::php((string) file_get_contents($work . '/src/' . $rel), $lexer);
			if ($before !== $after) {
				$bad[] = "FAIL: token stream changed by comment strip: src/{$rel}" . $this->firstDifference($before, $after);
			}
		}
		foreach ($css as $rel) {
			if (Filter::css((string) file_get_contents($root . '/resources/css/' . $rel)) !== Filter::css((string) file_get_contents($work . '/css/' . $rel))) {
				$bad[] = "FAIL: CSS content changed by comment strip: resources/css/{$rel}";
			}
		}
		TreeFiles::remove($work);
		foreach ($bad as $line) {
			fwrite($err, $line . "\n");
		}
		if ($bad !== []) {
			fwrite($err, 'RED: token equivalence violated (checked ' . count($php) . ' PHP files, ' . count($css) . " CSS files).\n");
			return 1;
		}
		fwrite($out, 'token equivalence holds (checked ' . count($php) . ' PHP files, ' . count($css) . ' CSS files' . ( $lexer ? '' : '; JS zones skipped: no lexer' ) . ").\n");
		return 0;
	}

	private function strip(string $root, string $dir, string $autoload): int
	{
		if ($this->stripper !== null) {
			return ( $this->stripper )($dir, $autoload);
		}
		return Process::run([ 'node', CoreBin::script('strip-comments', $root), $dir, '--autoload=' . $autoload ])['code'];
	}

	private function firstDifference(string $before, string $after): string
	{
		$a = explode("\n", $before);
		$b = explode("\n", $after);
		foreach ($a as $i => $line) {
			if (( $b[ $i ] ?? null ) !== $line) {
				return "\n  first difference at token line " . ( $i + 1 ) . ': «' . $line . '» → «' . ( $b[ $i ] ?? '(end)' ) . '»';
			}
		}
		return '';
	}
}

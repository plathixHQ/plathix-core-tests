<?php

declare(strict_types=1);

namespace Plathix\DevBin\CssFlatRoot;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Process;

/**
 * CLI `check-css-flat-root <root> <file> [<diff range>]` (replacement for `check-css-flat-root.sh`): in added lines
 * of the file, a new flat multi-word class `.plathix-word-word` is allowed only if such a line already occurs
 * in tracked `*.css`/`*.php`/`*.js` files of the base state (`HEAD`, or `<base>` for the `<base>..<head>` range). A single-word root always passes (the name ends at `__`, so a BEM element of a single-word block does too); the modifier (`--…`) is discarded. The default range is the index (`--cached`).
 * Exit codes: 0 — no new flat classes; 1 — found; 2 — git did not run successfully.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) < 2 || count($args) > 3) {
			fwrite($err, "Usage: check-css-flat-root <repository root> <file> [<diff range>]\n");
			return 2;
		}
		[ $root, $file ] = [ rtrim($args[0], '/'), $args[1] ];
		$range           = $args[2] ?? '--cached';
		$base            = str_contains($range, '..') ? substr($range, 0, (int) strpos($range, '..')) : 'HEAD';
		$diff            = Process::run([ 'git', '-C', $root, 'diff', $range, '--', $file ]);
		if ($diff['code'] !== 0) {
			fwrite($err, 'check-css-flat-root: git diff did not run successfully: ' . trim($diff['output']) . "\n");
			return 2;
		}
		$report = [];
		foreach (explode("\n", $diff['output']) as $line) {
			if (! str_starts_with($line, '+') || str_starts_with($line, '+++')) {
				continue;
			}
			preg_match_all('/\.plathix-[a-zA-Z0-9]+(?:-[a-zA-Z0-9]+)*/', $line, $m);
			foreach (array_unique($m[0]) as $dotted) {
				$cls = (string) preg_replace('/--.*$/', '', substr($dotted, 1));
				if (preg_match('/^plathix-[a-zA-Z0-9]+$/', $cls) === 1 || isset($report[ $cls ])) {
					continue;
				}
				$seen = Process::run([ 'git', '-C', $root, 'grep', '-qF', '-e', $cls, $base, '--', '*.css', '*.php', '*.js' ]);
				if ($seen['code'] === 0) {
					continue;
				}
				if ($seen['code'] !== 1) {
					fwrite($err, 'check-css-flat-root: search in the base state did not run successfully: ' . trim($seen['output']) . "\n");
					return 2;
				}
				$report[ $cls ] = "  {$file}: .{$cls}";
			}
		}
		if ($report !== []) {
			fwrite($err, "check-css-flat-root: new flat plathix class not found anywhere in the base state:\n\n" . implode("\n", $report) . "\n\nIf this is a BEM element of an existing block, use __ (plathix-<block>__<element>).\nIf this is a new standalone root block, use a single-word name (plathix-<word>).\n");
			return 1;
		}
		return 0;
	}
}

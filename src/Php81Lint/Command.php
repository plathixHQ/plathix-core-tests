<?php

declare(strict_types=1);

namespace Plathix\DevBin\Php81Lint;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Process;

/**
 * CLI `php81-lint [<file> ...]` (replacement for `php81-lint.py`): actual PHP parsing on the minimum declared version 8.1 —
 * the interpreter itself rejects 8.2+ constructs unknown to its template list. The version of the file in the index is checked (the one
 * that will be committed). Without arguments — all staged `*.php` files except `vendor/`. Interpreter: `PLX_PHP81` or `php8.1` from PATH;
 * without it (or if it is not 8.1), parsing is impossible, and that is an error, not a silent skip.
 * Exit: 0 — everything parses; 1 — syntax error (file name and first output line); 2 — cannot check.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		try {
			$php = $this->interpreter();
		} catch (\RuntimeException $e) {
			fwrite($err, 'php81-lint: ' . $e->getMessage() . "\n");
			return 2;
		}
		$files = $args;
		if ($files === []) {
			$names = Process::run([ 'git', 'diff', '--cached', '--name-only', '--diff-filter=ACMR', '-z' ]);
			if ($names['code'] !== 0) {
				fwrite($err, 'php81-lint: git diff failed: ' . trim($names['output']) . "\n");
				return 2;
			}
			$files = array_values(array_filter(explode("\0", $names['output']), static fn (string $p): bool => str_ends_with($p, '.php') && ! str_starts_with($p, 'vendor/')));
		}
		$bad = 0;
		foreach ($files as $path) {
			$blob = Process::run([ 'git', 'show', ':' . $path ]);
			if ($blob['code'] !== 0) {
				fwrite($err, "php81-lint: {$path}: not in the index\n");
				return 2;
			}
			$lint = Process::run([ $php, '-l' ], null, [], $blob['output']);
			if ($lint['code'] !== 0) {
				$bad++;
				fwrite($err, "php81-lint: {$path}: " . $this->firstError($lint['output']) . "\n");
			}
		}
		if ($bad > 0) {
			return 1;
		}
		fwrite($out, 'php81-lint: OK — ' . count($files) . " file(s) parse on PHP 8.1\n");
		return 0;
	}

	/** @throws \RuntimeException */
	private function interpreter(): string
	{
		$candidate = (string) getenv('PLX_PHP81');
		if ($candidate === '') {
			$which     = Process::run([ 'which', 'php8.1' ]);
			$candidate = $which['code'] === 0 ? trim($which['output']) : '';
		}
		if ($candidate === '') {
			throw new \RuntimeException('php8.1 not found (PLX_PHP81 or PATH): cannot check 8.1 syntax without it');
		}
		try {
			$ver = Process::run([ $candidate, '-r', 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;' ]);
		} catch (\RuntimeException $e) {
			throw new \RuntimeException($candidate . ' does not start: ' . $e->getMessage());
		}
		if ($ver['code'] !== 0 || trim($ver['output']) !== '8.1') {
			throw new \RuntimeException($candidate . ' is PHP ' . ( trim($ver['output']) === '' ? '?' : trim($ver['output']) ) . ', but 8.1 is required: parsing on another version proves nothing');
		}
		return $candidate;
	}

	private function firstError(string $text): string
	{
		foreach (explode("\n", $text) as $line) {
			if (trim($line) !== '' && ! str_starts_with($line, 'No syntax errors')) {
				return trim($line);
			}
		}
		return 'no message';
	}
}

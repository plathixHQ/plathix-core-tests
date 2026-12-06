<?php

declare(strict_types=1);

namespace Plathix\DevBin\InternalRefFormat;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Process;

/**
 * CLI `check-internal-ref-format [<repository root>]` (replaces `internal_ref_format.py`): the format of the internal reference tag
 * in the files of the index (`git show :path`, not the working tree). Violations: an empty tag, a tag with no closing bracket on the same line,
 * nested brackets. Checked: `*.php`, `*.js`, `*.css`, `*.md`, `*.sh`, `*.py`, `*.yml`, `*.yaml`, `*.json`.
 * Exit: 0 clean; 1 violations (`pre-commit: path:line:text` and a summary on stderr); 2 git failed.
 */
final class Command implements Runnable
{
	private const EXTENSIONS = [ '.php', '.js', '.css', '.md', '.sh', '.py', '.yml', '.yaml', '.json' ];

	// The tag name is assembled from parts: the whole name must not appear in the sources of this package.
	private const TAG = '@internal' . '-ref';

	public function run(array $args, $out, $err): int
	{
		if (count($args) > 1) {
			fwrite($err, "Usage: check-internal-ref-format [<repository root>]\n");
			return 2;
		}
		$root  = $args[0] ?? '.';
		$names = Process::run([ 'git', '-C', $root, 'diff', '--cached', '--name-only', '-z', '--diff-filter=ACMR' ]);
		if ($names['code'] !== 0) {
			fwrite($err, 'check-internal-ref-format: git diff failed: ' . trim($names['output']) . "\n");
			return 2;
		}
		$tag = preg_quote(self::TAG, '/');
		$bad = '/' . $tag . '\(\s*\)|' . $tag . '\([^)]*$|' . $tag . '\([^()]*\(/';
		$hit = false;
		foreach (explode("\0", $names['output']) as $path) {
			if ($path === '' || ! $this->watched($path)) {
				continue;
			}
			$shown = Process::run([ 'git', '-C', $root, 'show', ':' . $path ]);
			if ($shown['code'] !== 0) {
				continue;
			}
			foreach (explode("\n", $shown['output']) as $i => $line) {
				if (preg_match($bad, $line) === 1) {
					fwrite($err, 'pre-commit: ' . $path . ':' . ( $i + 1 ) . ':' . $line . "\n");
					$hit = true;
				}
			}
		}
		if ($hit) {
			fwrite($err, 'PRE-COMMIT BLOCKED (internal-ref): invalid format of ' . self::TAG . " (empty tag, tag not closed on its line, nested brackets) — fix before committing.\n");
			return 1;
		}
		return 0;
	}

	private function watched(string $path): bool
	{
		foreach (self::EXTENSIONS as $ext) {
			if (str_ends_with($path, $ext)) {
				return true;
			}
		}
		return false;
	}
}

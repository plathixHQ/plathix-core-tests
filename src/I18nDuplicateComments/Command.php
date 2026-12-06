<?php

declare(strict_types=1);

namespace Plathix\DevBin\I18nDuplicateComments;

use Plathix\DevBin\Runnable;


/**
 * CLI gate for duplicate translator comments:
 * `check-i18n-duplicate-translator-comments (--repo=<repository root> | <source directory> ...)`.
 * With `--repo`, directories are taken from `source_paths` in the repository's `bin/build-i18n.config.json` file (the sole
 * owner of the list). Exit codes: 0 — no conflicts; 1 — conflicts found; 2 — missing arguments, config, or directory.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		$roots = [];
		foreach ($args as $arg) {
			if (str_starts_with($arg, '--repo=')) {
				$repo   = rtrim(substr($arg, strlen('--repo=')), '/');
				$config = json_decode((string) @file_get_contents($repo . '/bin/build-i18n.config.json'), true);
				$paths  = is_array($config) && is_array($config['source_paths'] ?? null) ? $config['source_paths'] : [];
				foreach ($paths as $path) {
					if (is_string($path)) {
						$roots[] = $repo . '/' . $path;
					}
				}
			} else {
				$roots[] = $arg;
			}
		}
		if ($roots === []) {
			fwrite($err, "Usage: check-i18n-duplicate-translator-comments (--repo=<root> | <source directory> ...)\n");
			return 2;
		}
		try {
			$conflicts = ( new Scanner() )->conflicts($roots);
		} catch (\RuntimeException $e) {
			fwrite($err, 'check-i18n-duplicate-translator-comments: ' . $e->getMessage() . "\n");
			return 2;
		}
		foreach ($conflicts as $msgid => $rows) {
			fwrite($err, "\nDUPLICATE TRANSLATOR COMMENT for msgid " . $msgid . ")\n");
			foreach ($rows as $row) {
				fwrite($err, '  ' . $row['file'] . ':' . $row['line'] . ': ' . $row['comment'] . "\n");
			}
		}
		return $conflicts === [] ? 0 : 1;
	}
}

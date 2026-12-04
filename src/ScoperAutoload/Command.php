<?php

declare(strict_types=1);

namespace Plathix\DevBin\ScoperAutoload;

use Plathix\DevBin\Runnable;

/**
 * Post-scoper autoload security gate: `verify-scoper-autoload <stage directory> [--allow=<name>]...`.
 *
 * `vendor/scoper-autoload.php` declares global aliases for functions from isolated libraries. A name that matched a
 * WordPress core function would replace it in the runtime environment. Therefore, every `function_exists('name')` in this
 * file must be in the allowlist (`--allow`, defaulting to `sysexit`); otherwise, the name either belongs to an isolated
 * library and should be added to the list, or it should be added to scoper's `exclude-functions` configuration. No file
 * means there is nothing to check (exit code 0).
 * Exit codes: 0 — clean; 1 — extra names found; 2 — arguments.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		$allowed = [];
		$pos     = [];
		foreach ($args as $arg) {
			if (str_starts_with($arg, '--allow=')) {
				$allowed[] = substr($arg, 8);
			} else {
				$pos[] = $arg;
			}
		}
		if (count($pos) !== 1) {
			fwrite($err, "Usage: verify-scoper-autoload <stage directory> [--allow=<name>]...\n");
			return 2;
		}
		$allowed = $allowed === [] ? [ 'sysexit' ] : $allowed;
		$file    = rtrim($pos[0], '/') . '/vendor/scoper-autoload.php';
		if (! is_file($file)) {
			return 0;
		}
		preg_match_all('/function_exists\(\'([a-zA-Z_][a-zA-Z0-9_]*)\'\)/', (string) file_get_contents($file), $m);
		$leaked = array_values(array_diff(array_unique($m[1]), $allowed));
		sort($leaked, SORT_STRING);
		if ($leaked === []) {
			return 0;
		}
		fwrite($err, "SCOPER LEAK: vendor/scoper-autoload.php declares global aliases outside the allowlist:\n");
		foreach ($leaked as $name) {
			fwrite($err, "  - {$name}\n");
		}
		fwrite($err, "This substitutes for core functions in the WP runtime. If the name genuinely belongs to the\nisolated library, add it to the allowlist (--allow); otherwise add it to 'exclude-functions'\nin scoper.inc.php.\n");
		return 1;
	}
}

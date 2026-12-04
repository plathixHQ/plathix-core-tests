<?php

declare(strict_types=1);

namespace Plathix\DevBin\Php81;

use Plathix\DevBin\Runnable;

use Plathix\DevBin\Support\PluginContext;
use Plathix\DevBin\Support\TreeFiles;

/**
 * CLI compatibility gate for PHP 8.1: `check-php81-compat <repository root> [file ...]`.
 * Without files, the entire `src/` and the plugin's main file are checked. Exit: 0 — clean; 1 — 8.2+ constructs found.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if ($args === []) {
			fwrite($err, "Usage: check-php81-compat <repository root> [file ...]\n");
			return 2;
		}
		$root = array_shift($args);
		try {
			$ctx = PluginContext::detect($root);
		} catch (\RuntimeException $e) {
			fwrite($err, 'check-php81-compat: ' . $e->getMessage() . "\n");
			return 1;
		}
		$files = $args !== [] ? $args : array_merge(
			array_map(static fn (string $rel): string => $ctx->root . '/' . $rel, TreeFiles::list($ctx->root, [ 'src' ], [], '.php')),
			[ $ctx->root . '/' . $ctx->mainFile() ]
		);
		$gate = new Gate();
		$fail = false;
		try {
			foreach ($files as $file) {
				if (! is_file($file) || ! str_ends_with($file, '.php')) {
					continue;
				}
				foreach ($gate->check($file, $file) as $violation) {
					fwrite($err, $violation['header'] . "\n" . implode("\n", $violation['lines']) . "\n");
					$fail = true;
				}
			}
		} catch (\RuntimeException $e) {
			fwrite($err, 'PHP81 FAIL: ' . $e->getMessage() . " — file was not checked.\n");
			return 1;
		}
		if (! $fail) {
			fwrite($out, 'PHP81 OK: no 8.2-only constructs found (' . count($files) . " files checked).\n");
		}
		return $fail ? 1 : 0;
	}
}

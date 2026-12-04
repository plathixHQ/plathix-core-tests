<?php

declare(strict_types=1);

namespace Plathix\DevBin\OptionWriteOrphans;

use Plathix\DevBin\Runnable;

use Plathix\DevBin\Support\PluginContext;

/**
 * CLI detector for write-only options and transients: `check-option-write-orphans <repository root>`.
 * Exit: 0 — “0 orphans”; 1 — keys without a reader or ambiguous write references exist; 2 — the check cannot be performed reliably.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 1) {
			fwrite($err, "Usage: check-option-write-orphans <repository root>\n");
			return 2;
		}
		try {
			$ctx    = PluginContext::detect($args[0]);
			$result = ( new Detector() )->detect((string) realpath($ctx->root), $ctx->slug);
		} catch (\RuntimeException $e) {
			fwrite($err, 'check-option-write-orphans: ' . $e->getMessage() . "\n");
			return 2;
		}
		if ($result['unresolved'] !== []) {
			fwrite($err, "check-option-write-orphans: ambiguous references to constants (cannot be resolved unambiguously; manual analysis required):\n");
			foreach ($result['unresolved'] as $ref) {
				fwrite($err, '  - ' . $ref . "\n");
			}
			return 1;
		}
		if ($result['orphans'] === []) {
			fwrite($out, "check-option-write-orphans: 0 orphans.\n");
			return 0;
		}
		fwrite($err, 'check-option-write-orphans: found ' . count($result['orphans']) . " key(s) without a reader:\n");
		foreach ($result['orphans'] as $key) {
			fwrite($err, '  - ' . $key . "\n");
		}
		return 1;
	}
}

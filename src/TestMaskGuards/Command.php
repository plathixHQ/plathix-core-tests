<?php

declare(strict_types=1);

namespace Plathix\DevBin\TestMaskGuards;

use Plathix\DevBin\Runnable;

use Plathix\DevBin\Support\PluginContext;

/**
 * CLI gate for new guards in tests: `check-no-new-test-mask-guards <repository root>` (Free or PRO).
 * Exit codes: 0 — no new guards; 1 — a file was found outside the exclusions and baseline; 2 — the check cannot be completed reliably.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 1) {
			fwrite($err, "Usage: check-no-new-test-mask-guards <repository root>\n");
			return 2;
		}
		try {
			$found = ( new Gate() )->scan(PluginContext::detect($args[0]));
		} catch (\RuntimeException $e) {
			fwrite($err, 'check-no-new-test-mask-guards: ' . $e->getMessage() . "\n");
			return 2;
		}
		foreach ($found as $rel => $rows) {
			fwrite($err, "\ncheck-no-new-test-mask-guards: FAILED " . $rel . " — new function_exists()/class_exists() guard outside tests/stubs.php and baseline\n" . implode("\n", $rows) . "\n");
		}
		if ($found === []) {
			fwrite($out, "check-no-new-test-mask-guards: OK — no new function_exists()/class_exists() guards outside stubs.php/baseline\n");
		}
		return $found === [] ? 0 : 1;
	}
}

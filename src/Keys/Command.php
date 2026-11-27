<?php

declare(strict_types=1);

namespace Plathix\DevBin\Keys;

use Plathix\DevBin\Runnable;

use Plathix\DevBin\Support\PluginContext;

/**
 * CLI гейта ключей `plathix_*`: `check-keys <корень репозитория>`.
 * Выход: 0 — «Keys check passed»; 1 — запрещённое использование найдено; 2 — проверку честно не выполнить.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 1) {
			fwrite($err, "Usage: check-keys <корень репозитория>\n");
			return 2;
		}
		try {
			$ctx   = PluginContext::detect($args[0]);
			$gate  = new Gate();
			$calls = $gate->findCalls($ctx);
			if ($calls !== []) {
				fwrite($out, implode("\n", $calls) . "\n");
				fwrite($out, $ctx->keysOwnerFile !== ''
					? 'Forbidden direct plathix_* transient/cache key usage found outside ' . $ctx->keysOwnerFile . "\n"
					: "Forbidden direct plathix_* transient/cache key literal in a transient/cache call (route through the owning class constant instead of a copy-paste literal)\n");
				return 1;
			}
			$assigned = $gate->findAssignments($ctx);
			if ($assigned !== []) {
				fwrite($out, implode("\n", $assigned) . "\n");
				fwrite($out, 'Forbidden plathix_* transient/cache key assigned to a variable/const outside ' . $ctx->keysOwnerFile . " (route it through Keys::transient)\n");
				return 1;
			}
		} catch (\RuntimeException $e) {
			fwrite($err, 'check-keys: ' . $e->getMessage() . "\n");
			return 2;
		}
		fwrite($out, "Keys check passed\n");
		return 0;
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\TestMaskGuards;

use Plathix\DevBin\Runnable;

use Plathix\DevBin\Support\PluginContext;

/**
 * CLI гейта новых guard в тестах: `check-no-new-test-mask-guards <корень репозитория>` (Free или PRO).
 * Выход: 0 — новых guard нет; 1 — найден файл вне исключений и baseline; 2 — проверку честно не выполнить.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 1) {
			fwrite($err, "Usage: check-no-new-test-mask-guards <корень репозитория>\n");
			return 2;
		}
		try {
			$found = ( new Gate() )->scan(PluginContext::detect($args[0]));
		} catch (\RuntimeException $e) {
			fwrite($err, 'check-no-new-test-mask-guards: ' . $e->getMessage() . "\n");
			return 2;
		}
		foreach ($found as $rel => $rows) {
			fwrite($err, "\ncheck-no-new-test-mask-guards: FAILED " . $rel . " — новый function_exists()/class_exists()-guard вне tests/stubs.php и вне baseline\n" . implode("\n", $rows) . "\n");
		}
		if ($found === []) {
			fwrite($out, "check-no-new-test-mask-guards: OK — нет новых function_exists()/class_exists()-guard вне stubs.php/baseline\n");
		}
		return $found === [] ? 0 : 1;
	}
}

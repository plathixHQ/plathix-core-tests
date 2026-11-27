<?php

declare(strict_types=1);

namespace Plathix\DevBin\OptionWriteOrphans;

use Plathix\DevBin\Runnable;

use Plathix\DevBin\Support\PluginContext;

/**
 * CLI детектора write-only опций и transient: `check-option-write-orphans <корень репозитория>`.
 * Выход: 0 — «0 сирот»; 1 — есть ключи без читателя или неоднозначные ссылки записи; 2 — проверку честно не выполнить.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 1) {
			fwrite($err, "Usage: check-option-write-orphans <корень репозитория>\n");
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
			fwrite($err, "check-option-write-orphans: неоднозначные ссылки на константу (не резолвятся однозначно, требуют ручного разбора):\n");
			foreach ($result['unresolved'] as $ref) {
				fwrite($err, '  - ' . $ref . "\n");
			}
			return 1;
		}
		if ($result['orphans'] === []) {
			fwrite($out, "check-option-write-orphans: 0 сирот.\n");
			return 0;
		}
		fwrite($err, 'check-option-write-orphans: найдено ' . count($result['orphans']) . " ключ(ей) без читателя:\n");
		foreach ($result['orphans'] as $key) {
			fwrite($err, '  - ' . $key . "\n");
		}
		return 1;
	}
}

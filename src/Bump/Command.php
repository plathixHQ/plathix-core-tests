<?php

declare(strict_types=1);

namespace Plathix\DevBin\Bump;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\PluginContext;

/**
 * CLI смены версии плагина: `bump-version <корень репозитория> X.Y.Z`.
 * Выход: 0 — версия сменена во всех местах; 2 — честно выполнить нельзя (формат версии, нет файла, нет места замены);
 * при отказе ни один файл не изменён: все новые тексты считаются до первой записи.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 2) {
			fwrite($err, "Usage: bump-version <корень репозитория> X.Y.Z\n");
			return 2;
		}
		[ $root, $version ] = $args;
		if (! Bumper::isValidVersion($version)) {
			fwrite($err, "Error: version must match X.Y.Z (got: {$version})\n");
			return 2;
		}
		try {
			$ctx   = PluginContext::detect($root);
			$files = [ $ctx->mainFile(), 'includes/bootstrap.php' ];
			if ($ctx->hasReadmeStableTag) {
				$files[] = 'readme.txt';
			}
			$old = [];
			foreach ($files as $rel) {
				$text = @file_get_contents($ctx->root . '/' . $rel);
				if ($text === false) {
					throw new \RuntimeException('expected file not found: ' . $ctx->root . '/' . $rel);
				}
				$old[ $rel ] = $text;
			}
			$current = Bumper::currentVersion($old[ $ctx->mainFile() ]);
			if ($current === null) {
				throw new \RuntimeException('could not find current Version in ' . $ctx->root . '/' . $ctx->mainFile());
			}
			$new = [
				$ctx->mainFile()         => Bumper::mainFile($old[ $ctx->mainFile() ], $version),
				'includes/bootstrap.php' => Bumper::bootstrap($old['includes/bootstrap.php'], $ctx->versionConstant, $version),
			];
			if ($ctx->hasReadmeStableTag) {
				$new['readme.txt'] = Bumper::readme($old['readme.txt'], $version);
			}
			foreach ($new as $rel => $text) {
				if (file_put_contents($ctx->root . '/' . $rel, $text) === false) {
					throw new \RuntimeException('cannot write ' . $ctx->root . '/' . $rel);
				}
			}
		} catch (\RuntimeException $e) {
			fwrite($err, 'Error: ' . $e->getMessage() . "\n");
			return 2;
		}
		fwrite($out, "{$ctx->slug} version bumped: {$current} -> {$version}\n");
		foreach (array_keys($new) as $rel) {
			fwrite($out, "  updated: {$rel}\n");
		}
		return 0;
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\ClassH1a;

use Plathix\DevBin\Runnable;

/**
 * CLI for the H1a class “PRO consumes a Free symbol newer than declared without a guard”: `class-H1a <PRO root> <Free src>`.
 * Reads the same `FreeDependencyManifest::DEPENDENCIES` manifest as the production PRO gate and checks it externally
 * against an explicit snapshot — ownership of the mechanism does not change. Exit: 0 — everything is present; 1 — arguments are missing or there are missing
 * symbols (they are printed); 20 — manifest missing (infrastructure).
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 2 || $args[0] === '' || $args[1] === '') {
			fwrite($err, "usage: class-H1a <pro-src-dir> <free-src-dir>\n");
			return 1;
		}
		$manifest = $args[0] . '/src/DevContracts/FreeDependencyManifest.php';
		if (! is_file($manifest)) {
			fwrite($err, 'class-H1a: INFRASTRUCTURE manifest not found: ' . $manifest . "\n");
			return 20;
		}
		$proc = proc_open(
			[ PHP_BINARY, '-d', 'display_errors=1', __DIR__ . '/worker.php', $manifest, $args[1] ],
			[ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ],
			$pipes
		);
		if (! is_resource($proc)) {
			fwrite($err, "class-H1a: INFRASTRUCTURE php did not start\n");
			return 20;
		}
		fwrite($out, (string) stream_get_contents($pipes[1]));
		fwrite($err, (string) stream_get_contents($pipes[2]));
		return proc_close($proc);
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin;

/** CLI gate: exit code 0 — clean, 1 — findings, 2 — the check cannot be honestly performed. */
interface Runnable
{
	/**
	 * @param list<string> $args
	 * @param resource     $out
	 * @param resource     $err
	 */
	public function run(array $args, $out, $err): int;
}

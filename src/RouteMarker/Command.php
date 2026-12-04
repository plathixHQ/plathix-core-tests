<?php

declare(strict_types=1);

namespace Plathix\DevBin\RouteMarker;

use Plathix\DevBin\Runnable;

/**
 * CLI `check-route-marker` (replacement for `check-route-marker.sh`): reads the issue body from stdin and checks that it contains
 * one of three route markers (`Root-Cause-Ref: #N`, `Distinct-Root-Cause-Evidence: …`, `New-Root-Cause: true`) on a line by itself.
 * Exit: 0 — marker found; 1 — not found.
 */
final class Command implements Runnable
{
	public function __construct(private ?string $input = null)
	{
	}

	public function run(array $args, $out, $err): int
	{
		$body = $this->input ?? (string) stream_get_contents(STDIN);
		return preg_match('/^(Root-Cause-Ref: #[0-9]+|Distinct-Root-Cause-Evidence: .+|New-Root-Cause: true)$/m', $body) === 1 ? 0 : 1;
	}
}

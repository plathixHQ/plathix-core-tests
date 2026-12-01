<?php

declare(strict_types=1);

namespace Plathix\DevBin\RouteMarker;

use Plathix\DevBin\Runnable;

/**
 * CLI `check-route-marker` (замена `check-route-marker.sh`): читает тело issue из stdin и проверяет, что в нём есть
 * один из трёх route-маркеров (`Root-Cause-Ref: #N`, `Distinct-Root-Cause-Evidence: …`, `New-Root-Cause: true`) целой строкой.
 * Выход: 0 — маркер найден; 1 — не найден.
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

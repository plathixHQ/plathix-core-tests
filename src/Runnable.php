<?php

declare(strict_types=1);

namespace Plathix\DevBin;

/** Гейт с интерфейсом командной строки: код выхода 0 — чисто, 1 — находки, 2 — проверку честно не выполнить. */
interface Runnable
{
	/**
	 * @param list<string> $args
	 * @param resource     $out
	 * @param resource     $err
	 */
	public function run(array $args, $out, $err): int;
}

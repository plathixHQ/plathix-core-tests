<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

/**
 * Private --exclusions list: a JSON array of records {function, line, mutation, detail?, reason, approved_by}.
 * An excluded mutation is not run and is counted separately; a record with no match (stale) or multiple matches results in code 2.
 *
 * @phpstan-type Entry array<string,mixed>
 * @phpstan-type Row array{file:string,name:string,kind:string,line:int,detail:string,start:int,end:int,text:string}
 */
final class Exclusions
{
	/**
	 * @return list<array<string,mixed>>
	 * @throws CannotRun
	 */
	public static function load(string $file): array
	{
		if (!is_file($file)) {
			throw new CannotRun("--exclusions: file not found: {$file}");
		}
		$entries = json_decode((string) file_get_contents($file), true);
		if (!is_array($entries) || !array_is_list($entries)) {
			throw new CannotRun('--exclusions: expected a JSON array of records');
		}
		$kinds = ['body', 'branch', 'param', 'field'];
		$seen  = [];
		foreach ($entries as $i => $e) {
			foreach (['function', 'mutation', 'reason', 'approved_by'] as $k) {
				if (!is_array($e) || !isset($e[$k]) || !is_string($e[$k]) || trim($e[$k]) === '') {
					throw new CannotRun("--exclusions: record #{$i} is missing the required field '{$k}' (an exclusion must have a reason and approver)");
				}
			}
			if (!isset($e['line']) || !is_int($e['line']) || !in_array($e['mutation'], $kinds, true)) {
				throw new CannotRun("--exclusions: record #{$i}: 'line' must be an integer and 'mutation' must be one of " . implode('|', $kinds));
			}
			$key = $e['function'] . '|' . $e['line'] . '|' . $e['mutation'] . '|' . ($e['detail'] ?? '');
			if (isset($seen[$key])) {
				throw new CannotRun("--exclusions: record #{$i} duplicates a previous record ({$key})");
			}
			$seen[$key] = true;
		}
		/** @var list<array<string,mixed>> $entries */
		return $entries;
	}

	/**
	 * Each record must match exactly one mutation of an existing function (across the entire tree, not only within the scope).
	 *
	 * @param  list<array<string,mixed>>             $entries
	 * @param  array<string,list<array<string,mixed>>> $existing function name → its mutations
	 * @throws CannotRun
	 */
	public static function verifyCurrent(array $entries, array $existing): void
	{
		foreach ($entries as $i => $e) {
			$hits = 0;
			foreach ($existing[ltrim((string) $e['function'], '\\')] ?? [] as $m) {
				if (self::matches($e, $m)) {
					$hits++;
				}
			}
			if ($hits > 1) {
				throw new CannotRun("--exclusions: record #{$i} is ambiguous — {$hits} mutations match it ({$e['function']}, line {$e['line']}, {$e['mutation']}): refine 'detail'; an exclusion must identify exactly one mutation");
			}
			if ($hits === 0) {
				throw new CannotRun("--exclusions: record #{$i} is stale — no {$e['mutation']} mutation in {$e['function']} on line {$e['line']}" . (isset($e['detail']) ? " ({$e['detail']})" : '') . ': review the list');
			}
		}
	}

	/**
	 * @param  list<array<string,mixed>> $plan
	 * @param  list<array<string,mixed>> $entries
	 * @return array{0:list<array<string,mixed>>,1:list<array{row:array<string,mixed>,reason:string,approved_by:string}>} remaining plan and excluded mutations
	 */
	public static function split(array $plan, array $entries): array
	{
		$kept     = [];
		$excluded = [];
		foreach ($plan as $row) {
			$ex = null;
			foreach ($entries as $e) {
				if (ltrim((string) $e['function'], '\\') === $row['name'] && self::matches($e, $row)) {
					$ex = $e;
					break;
				}
			}
			if ($ex === null) {
				$kept[] = $row;
			} else {
				$excluded[] = ['row' => $row, 'reason' => (string) $ex['reason'], 'approved_by' => (string) $ex['approved_by']];
			}
		}
		return [$kept, $excluded];
	}

	/**
	 * @param array<string,mixed> $e
	 * @param array<string,mixed> $m
	 */
	private static function matches(array $e, array $m): bool
	{
		return $m['kind'] === $e['mutation'] && $m['line'] === $e['line'] && (!isset($e['detail']) || str_contains((string) $m['detail'], (string) $e['detail']));
	}
}

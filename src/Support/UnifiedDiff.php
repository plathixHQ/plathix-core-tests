<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/**
 * Построчный unified-diff без контекста (`n=0`) в том же виде, что у `difflib.unified_diff(..., lineterm='', n=0)`:
 * заголовки `--- имя`/`+++ имя`, затем `@@ -a,b +c,d @@` и строки `-`/`+`. Совпадающие блоки ищутся рекурсивно по самому
 * длинному общему отрезку (раньше в первой последовательности, при равенстве — раньше во второй), без «мусорных» строк.
 */
final class UnifiedDiff
{
	/**
	 * @param list<string> $a
	 * @param list<string> $b
	 * @return list<string>
	 */
	public static function lines(array $a, array $b, string $fromName, string $toName): array
	{
		$ops    = self::opcodes($a, $b);
		$groups = self::groups($ops);
		$out    = [];
		foreach ($groups as $i => $group) {
			if ($i === 0) {
				$out[] = '--- ' . $fromName;
				$out[] = '+++ ' . $toName;
			}
			$first = $group[0];
			$last  = $group[ count($group) - 1 ];
			$out[] = '@@ -' . self::range($first[1], $last[2]) . ' +' . self::range($first[3], $last[4]) . ' @@';
			foreach ($group as [ $tag, $i1, $i2, $j1, $j2 ]) {
				if ($tag === 'replace' || $tag === 'delete') {
					foreach (array_slice($a, $i1, $i2 - $i1) as $line) {
						$out[] = '-' . $line;
					}
				}
				if ($tag === 'replace' || $tag === 'insert') {
					foreach (array_slice($b, $j1, $j2 - $j1) as $line) {
						$out[] = '+' . $line;
					}
				}
			}
		}
		return $out;
	}

	private static function range(int $start, int $stop): string
	{
		$begin  = $start + 1;
		$length = $stop - $start;
		if ($length === 1) {
			return (string) $begin;
		}
		if ($length === 0) {
			$begin--;
		}
		return $begin . ',' . $length;
	}

	/**
	 * @param list<string> $a
	 * @param list<string> $b
	 * @return list<array{0:string,1:int,2:int,3:int,4:int}>
	 */
	private static function opcodes(array $a, array $b): array
	{
		$index = [];
		foreach ($b as $j => $line) {
			$index[ $line ][] = $j;
		}
		$blocks = [];
		$queue  = [ [ 0, count($a), 0, count($b) ] ];
		while ($queue !== []) {
			[ $alo, $ahi, $blo, $bhi ] = array_pop($queue);
			[ $i, $j, $k ]             = self::longest($a, $index, $alo, $ahi, $blo, $bhi);
			if ($k === 0) {
				continue;
			}
			$blocks[] = [ $i, $j, $k ];
			if ($alo < $i && $blo < $j) {
				$queue[] = [ $alo, $i, $blo, $j ];
			}
			if ($i + $k < $ahi && $j + $k < $bhi) {
				$queue[] = [ $i + $k, $ahi, $j + $k, $bhi ];
			}
		}
		usort($blocks, static fn (array $x, array $y): int => [ $x[0], $x[1] ] <=> [ $y[0], $y[1] ]);
		$merged = [];
		foreach ($blocks as $block) {
			$prev = $merged === [] ? null : $merged[ count($merged) - 1 ];
			if ($prev !== null && $prev[0] + $prev[2] === $block[0] && $prev[1] + $prev[2] === $block[1]) {
				$merged[ count($merged) - 1 ][2] += $block[2];
			} else {
				$merged[] = $block;
			}
		}
		$merged[] = [ count($a), count($b), 0 ];
		$ops      = [];
		$i        = 0;
		$j        = 0;
		foreach ($merged as [ $ai, $bj, $size ]) {
			$tag = '';
			if ($i < $ai && $j < $bj) {
				$tag = 'replace';
			} elseif ($i < $ai) {
				$tag = 'delete';
			} elseif ($j < $bj) {
				$tag = 'insert';
			}
			if ($tag !== '') {
				$ops[] = [ $tag, $i, $ai, $j, $bj ];
			}
			$i = $ai + $size;
			$j = $bj + $size;
			if ($size > 0) {
				$ops[] = [ 'equal', $ai, $i, $bj, $j ];
			}
		}
		return $ops;
	}

	/**
	 * @param list<string>             $a
	 * @param array<string,list<int>>  $index
	 * @return array{0:int,1:int,2:int}
	 */
	private static function longest(array $a, array $index, int $alo, int $ahi, int $blo, int $bhi): array
	{
		$bestI    = $alo;
		$bestJ    = $blo;
		$bestSize = 0;
		$j2len    = [];
		for ($i = $alo; $i < $ahi; $i++) {
			$new = [];
			foreach ($index[ $a[ $i ] ] ?? [] as $j) {
				if ($j < $blo) {
					continue;
				}
				if ($j >= $bhi) {
					break;
				}
				$k          = ( $j2len[ $j - 1 ] ?? 0 ) + 1;
				$new[ $j ] = $k;
				if ($k > $bestSize) {
					$bestI    = $i - $k + 1;
					$bestJ    = $j - $k + 1;
					$bestSize = $k;
				}
			}
			$j2len = $new;
		}
		return [ $bestI, $bestJ, $bestSize ];
	}

	/**
	 * @param list<array{0:string,1:int,2:int,3:int,4:int}> $ops
	 * @return list<list<array{0:string,1:int,2:int,3:int,4:int}>>
	 */
	private static function groups(array $ops): array
	{
		if ($ops === []) {
			return [];
		}
		$groups = [];
		$group  = [];
		foreach ($ops as [ $tag, $i1, $i2, $j1, $j2 ]) {
			if ($tag === 'equal') {
				if ($group !== []) {
					$groups[] = $group;
					$group    = [];
				}
				continue;
			}
			$group[] = [ $tag, $i1, $i2, $j1, $j2 ];
		}
		if ($group !== []) {
			$groups[] = $group;
		}
		return $groups;
	}
}

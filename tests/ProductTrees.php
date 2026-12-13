<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

/**
 * Roots of the product trees on which the cross-checks and behaviour tests run. Taken from the variables
 * `PLATHIX_FREE_ROOT` / `PLATHIX_PRO_ROOT`, otherwise the neighbouring directories `Free` and `Pro`. No tree means an exception,
 * so the test turns red instead of being skipped silently.
 */
final class ProductTrees
{
	public static function free(): string
	{
		return self::resolve('PLATHIX_FREE_ROOT', 'Free');
	}

	/**
	 * The built Free PRO stands on (its `analysis` tree with the test harness), from the variable PRO itself reads —
	 * `PLATHIX_FREE_DIR`. There is no neighbouring default: Free's source tree is never a built Free.
	 */
	public static function builtFree(): string
	{
		$dir = getenv('PLATHIX_FREE_DIR');
		if (! is_string($dir) || $dir === '' || ! is_dir($dir)) {
			throw new \RuntimeException('no built Free: set PLATHIX_FREE_DIR to the built Free PRO stands on');
		}
		return $dir;
	}

	public static function pro(): string
	{
		return self::resolve('PLATHIX_PRO_ROOT', 'Pro');
	}

	/** Full class name in the PRO namespace; PRO classes are loaded on the fly and invisible to static analysis. */
	public static function proClass(string $relative): string
	{
		return 'PlathixPro\\' . $relative;
	}

	private static function resolve(string $env, string $sibling): string
	{
		$fromEnv = getenv($env);
		$path    = is_string($fromEnv) && $fromEnv !== '' ? $fromEnv : dirname(__DIR__, 2) . '/' . $sibling;
		if (! is_dir($path)) {
			throw new \RuntimeException('no product tree: ' . $path . ' (set ' . $env . ')');
		}
		return $path;
	}
}

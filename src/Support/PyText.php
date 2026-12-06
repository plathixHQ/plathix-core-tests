<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/**
 * String operations the gate port from python needs: trimming Unicode whitespace and slicing by characters.
 * The single place where this is written down, so the gates do not write their own trim/substr.
 */
final class PyText
{
	/** Trims Unicode whitespace on the right. */
	public static function rstrip(string $text): string
	{
		return (string) preg_replace('/\s+$/u', '', $text);
	}

	/** Trims Unicode whitespace on the left. */
	public static function lstrip(string $text): string
	{
		return (string) preg_replace('/^\s+/u', '', $text);
	}

	/** Trims Unicode whitespace on both sides. */
	public static function strip(string $text): string
	{
		return self::lstrip(self::rstrip($text));
	}

	/** Slice by characters (not by bytes). */
	public static function head(string $text, int $length): string
	{
		return mb_substr($text, 0, $length, 'UTF-8');
	}

	/** Joins paths by the rule of python `os.path.join` for two components. */
	public static function joinPath(string $base, string $name): string
	{
		return str_ends_with($base, '/') ? $base . $name : $base . '/' . $name;
	}

	/** The first character is a lowercase letter. */
	public static function startsWithLower(string $text): bool
	{
		if ($text === '') {
			return false;
		}
		$first = mb_substr($text, 0, 1, 'UTF-8');
		return mb_strtolower($first, 'UTF-8') === $first && mb_strtoupper($first, 'UTF-8') !== $first;
	}
}

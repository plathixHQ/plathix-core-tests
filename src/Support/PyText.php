<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/**
 * Операции над строкой, нужные порту гейтов с python: обрезка Unicode-пробелов и срезы по символам.
 * Единственное место, где это записано, чтобы гейты не писали свои trim/substr.
 */
final class PyText
{
	/** Обрезает Unicode-пробелы справа. */
	public static function rstrip(string $text): string
	{
		return (string) preg_replace('/\s+$/u', '', $text);
	}

	/** Обрезает Unicode-пробелы слева. */
	public static function lstrip(string $text): string
	{
		return (string) preg_replace('/^\s+/u', '', $text);
	}

	/** Обрезает Unicode-пробелы с обеих сторон. */
	public static function strip(string $text): string
	{
		return self::lstrip(self::rstrip($text));
	}

	/** Срез по символам (не по байтам). */
	public static function head(string $text, int $length): string
	{
		return mb_substr($text, 0, $length, 'UTF-8');
	}

	/** Соединение путей по правилу python `os.path.join` для двух компонентов. */
	public static function joinPath(string $base, string $name): string
	{
		return str_ends_with($base, '/') ? $base . $name : $base . '/' . $name;
	}

	/** Первый символ — строчная буква. */
	public static function startsWithLower(string $text): bool
	{
		if ($text === '') {
			return false;
		}
		$first = mb_substr($text, 0, 1, 'UTF-8');
		return mb_strtolower($first, 'UTF-8') === $first && mb_strtoupper($first, 'UTF-8') !== $first;
	}
}

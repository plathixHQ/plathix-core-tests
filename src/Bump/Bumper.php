<?php

declare(strict_types=1);

namespace Plathix\DevBin\Bump;

/**
 * Чистая логика смены версии: принимает тексты файлов, возвращает новые. Единственный владелец правил замены
 * трёх мест версии (заголовок главного файла, константа в bootstrap, `Stable tag` в readme).
 */
final class Bumper
{
	private const VERSION = '[0-9]+\.[0-9]+\.[0-9]+';

	public static function isValidVersion(string $version): bool
	{
		return preg_match('/^' . self::VERSION . '\z/', $version) === 1;
	}

	/** Текущая версия — первое `Version: X.Y.Z` главного файла; null, если заголовка нет. */
	public static function currentVersion(string $mainFile): ?string
	{
		return preg_match('/Version:[ \t]*(' . self::VERSION . ')/', $mainFile, $m) === 1 ? $m[1] : null;
	}

	/**
	 * @throws \RuntimeException шаблон не нашёл места замены: версия не сменена бы, а команда сказала бы «обновлено»
	 */
	public static function mainFile(string $text, string $version): string
	{
		return self::replace('/^(.*\*[ \t]*Version:[ \t]*)' . self::VERSION . '/m', $text, $version, 'заголовок `Version:`');
	}

	/**
	 * @throws \RuntimeException
	 */
	public static function bootstrap(string $text, string $constant, string $version): string
	{
		$pattern = '/(define\(\s*\'' . preg_quote($constant, '/') . '\',\s*\')' . self::VERSION . '(\')/';
		return self::replace($pattern, $text, $version, 'константа ' . $constant, true);
	}

	/**
	 * @throws \RuntimeException
	 */
	public static function readme(string $text, string $version): string
	{
		return self::replace('/(Stable tag:[ \t]*)' . self::VERSION . '/', $text, $version, '`Stable tag:`');
	}

	/** @throws \RuntimeException */
	private static function replace(string $pattern, string $text, string $version, string $what, bool $closing = false): string
	{
		$result = preg_replace($pattern, '${1}' . $version . ($closing ? '${2}' : ''), $text, -1, $count);
		if ($result === null || $count === 0) {
			throw new \RuntimeException('не найдено место замены версии: ' . $what);
		}
		return $result;
	}
}

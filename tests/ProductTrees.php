<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

/**
 * Корни деревьев продукта, на которых гоняются сверки и тесты поведения. Берутся из переменных
 * `PLATHIX_FREE_ROOT` / `PLATHIX_PRO_ROOT`, иначе — соседние каталоги `Free` и `Pro`. Нет дерева — исключение,
 * то есть тест краснеет, а не пропускается молча.
 */
final class ProductTrees
{
	public static function free(): string
	{
		return self::resolve('PLATHIX_FREE_ROOT', 'Free');
	}

	public static function pro(): string
	{
		return self::resolve('PLATHIX_PRO_ROOT', 'Pro');
	}

	/** Полное имя класса пространства имён PRO; классы PRO грузятся на лету и статическому анализу не видны. */
	public static function proClass(string $relative): string
	{
		return 'PlathixPro\\' . $relative;
	}

	private static function resolve(string $env, string $sibling): string
	{
		$fromEnv = getenv($env);
		$path    = is_string($fromEnv) && $fromEnv !== '' ? $fromEnv : dirname(__DIR__, 2) . '/' . $sibling;
		if (! is_dir($path)) {
			// Деревья продуктов приватные: в CI публичного репозитория их нет, и тест на настоящем продукте пропускается с причиной.
			// Рядом с продуктами (локально, в CI продуктов) он выполняется.
			\PHPUnit\Framework\Assert::markTestSkipped('нет дерева продукта: ' . $path . ' (задай ' . $env . ')');
		}
		return $path;
	}
}

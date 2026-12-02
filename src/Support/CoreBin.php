<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/**
 * Скрипты пакета `core-bin` (сборка и релиз, JS на node). Пакет подключается в продукт как dev-зависимость npm под именем
 * `plathix-core-bin`; здесь он ищется по переменной CORE_BIN, затем в `node_modules/plathix-core-bin` продукта (версия,
 * закреплённая продуктом), затем рядом с этим репозиторием (`../core-bin`, раскладка разработчика). Единственное место,
 * где записан этот поиск.
 */
final class CoreBin
{
	private const PACKAGE = 'plathix-core-bin';

	/** @throws \RuntimeException пакет не найден */
	public static function script(string $name, ?string $productRoot = null): string
	{
		$candidates = [ (string) getenv('CORE_BIN') ];
		if ($productRoot !== null) {
			$candidates[] = rtrim($productRoot, '/') . '/node_modules/' . self::PACKAGE;
		}
		$candidates[] = dirname(__DIR__, 3) . '/core-bin';
		foreach ($candidates as $dir) {
			if ($dir !== '' && is_file($dir . '/package.json')) {
				return $dir . '/bin/' . $name . '.js';
			}
		}
		throw new \RuntimeException('пакет core-bin не найден (CORE_BIN, <продукт>/node_modules/' . self::PACKAGE . ', ../core-bin)');
	}
}

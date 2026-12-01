<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/**
 * Скрипты пакета `core-bin` (сборка и релиз, JS на node). Пакет подключается в продукт как dev-зависимость npm; здесь он
 * ищется по переменной CORE_BIN, затем рядом с репозиторием (`../core-bin`), затем в `node_modules/core-bin` корня,
 * из которого запущены тесты. Единственное место, где записан этот поиск.
 */
final class CoreBin
{
	/** @throws \RuntimeException пакет не найден */
	public static function script(string $name, ?string $productRoot = null): string
	{
		$candidates = [ (string) getenv('CORE_BIN'), dirname(__DIR__, 3) . '/core-bin' ];
		if ($productRoot !== null) {
			$candidates[] = rtrim($productRoot, '/') . '/node_modules/core-bin';
		}
		foreach ($candidates as $dir) {
			if ($dir !== '' && is_file($dir . '/package.json')) {
				return $dir . '/bin/' . $name . '.js';
			}
		}
		throw new \RuntimeException('пакет core-bin не найден (CORE_BIN, ../core-bin, <продукт>/node_modules/core-bin)');
	}
}

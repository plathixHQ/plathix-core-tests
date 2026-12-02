<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use Plathix\DevBin\Support\CoreBin as SupportCoreBin;

/**
 * Запускает скрипт пакета `core-bin` (сборка и релиз, JS на node) как внешнюю программу: тесты инфраструктуры живут
 * здесь, на PHP, а сама инфраструктура — в своём пакете. Пакет ищется по переменной CORE_BIN, затем рядом с
 * репозиторием (`../core-bin`) — см. `Support\CoreBin`.
 */
final class CoreBin
{
	/**
	 * @param list<string>        $args
	 * @param array<string,string> $env добавка к окружению
	 * @param string|null          $cwd рабочий каталог запуска
	 * @return array{0:int,1:string,2:string} код выхода, stdout, stderr
	 */
	public static function run(string $script, array $args, array $env = [], ?string $cwd = null): array
	{
		$proc = proc_open(
			array_merge([ self::node(), SupportCoreBin::script($script) ], $args),
			[ 0 => [ 'file', '/dev/null', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ],
			$pipes,
			$cwd,
			$env === [] ? null : array_merge(getenv(), $env)
		);
		if (! is_resource($proc)) {
			throw new \RuntimeException('node не запустился');
		}
		$out = (string) stream_get_contents($pipes[1]);
		$err = (string) stream_get_contents($pipes[2]);
		return [ proc_close($proc), $out, $err ];
	}

	/**
	 * Абсолютный путь к `node` из PATH самого процесса тестов. Тесты подменяют PATH дочернего процесса каталогом заглушек, а
	 * поиск программы по имени в PHP 8.1 идёт по PATH нового окружения — по имени `node` там не нашёлся бы (код 127).
	 */
	public static function node(): string
	{
		foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
			if ($dir !== '' && is_file($dir . '/node') && is_executable($dir . '/node')) {
				return $dir . '/node';
			}
		}
		throw new \RuntimeException('node не найден в PATH');
	}
}

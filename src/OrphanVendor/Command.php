<?php

declare(strict_types=1);

namespace Plathix\DevBin\OrphanVendor;

use Plathix\DevBin\Runnable;

/**
 * Механическая проверка «каждый .php внутри prod vendor-пакета достижим через composer autoload»:
 * `find-orphan-vendor-files <каталог сборки> <classmap.php> <psr4.php> <installed.json> <пакет>...`.
 *
 * Печатает по одной строке `vendor/<пакет>/<путь>` на файл без читателя; пустой вывод — всё покрыто.
 * Найденные файлы код выхода не меняют (решение «упасть или нет» — за вызывающим); выход 2 — входные
 * файлы не найдены или не читаются (проверку честно выполнить нельзя).
 * Исключений по точному пути нет: до первой подтверждённой живой находки они не заводятся.
 */
final class Command implements Runnable
{
	/**
	 * Пакеты с собственной не-composer загрузкой: гейт не видит, какие файлы грузятся вручную, и давал бы
	 * десятки ложных находок — пакет пропускается целиком.
	 *
	 * @var array<string,string>
	 */
	private const NON_COMPOSER_PACKAGES = [
		'woocommerce/action-scheduler' => 'собственный require-based bootstrap (action-scheduler.php), не composer autoload — см. scoper.inc.php',
	];

	private const CLASS_DECLARATION = '/^\s*(abstract\s+|final\s+)?(class|interface|trait|enum)\s+/mi';

	public function run(array $args, $out, $err): int
	{
		if (count($args) < 4) {
			fwrite($err, "Usage: find-orphan-vendor-files <каталог сборки> <classmap.php> <psr4.php> <installed.json> [<пакет>...]\n");
			return 2;
		}
		[ $stageDir, $classmapFile, $psr4File, $installedFile ] = $args;
		$packages = array_slice($args, 4);
		if (! is_file($classmapFile) || ! is_file($psr4File) || ! is_file($installedFile)) {
			fwrite($err, "find-orphan-vendor-files: один из входных файлов не найден\n");
			return 2;
		}
		$classmap  = require $classmapFile;
		$psr4      = require $psr4File;
		$installed = json_decode((string) file_get_contents($installedFile), true);
		if (! is_array($classmap) || ! is_array($psr4) || ! is_array($installed)) {
			fwrite($err, "find-orphan-vendor-files: входные файлы разобрать не удалось\n");
			return 2;
		}

		$vendorDir     = $stageDir . '/vendor';
		$classmapPaths = [];
		foreach ($classmap as $path) {
			$real = realpath((string) $path);
			if ($real !== false) {
				$classmapPaths[ $real ] = true;
			}
		}
		$filesAutoload = $this->filesAutoloadPaths($installed, $vendorDir);

		foreach ($packages as $pkg) {
			if (isset(self::NON_COMPOSER_PACKAGES[ $pkg ]) || ! is_dir($vendorDir . '/' . $pkg)) {
				continue;
			}
			foreach ($this->orphansOf($pkg, $vendorDir, $psr4, $classmapPaths, $filesAutoload) as $orphan) {
				fwrite($out, $orphan . "\n");
			}
		}
		return 0;
	}

	/**
	 * @param array<mixed>        $installed
	 * @return array<string,true>
	 */
	private function filesAutoloadPaths(array $installed, string $vendorDir): array
	{
		$paths = [];
		foreach ((array) ($installed['packages'] ?? []) as $info) {
			$base = $vendorDir . '/' . ( $info['name'] ?? '' );
			foreach ((array) ($info['autoload']['files'] ?? []) as $rel) {
				$abs = realpath($base . '/' . $rel);
				if ($abs !== false) {
					$paths[ $abs ] = true;
				}
			}
		}
		return $paths;
	}

	/**
	 * @param array<mixed>        $psr4
	 * @param array<string,true>  $classmapPaths
	 * @param array<string,true>  $filesAutoload
	 * @return list<string>
	 */
	private function orphansOf(string $pkg, string $vendorDir, array $psr4, array $classmapPaths, array $filesAutoload): array
	{
		$pkgDir  = (string) realpath($vendorDir . '/' . $pkg);
		$baseDirs = [];
		foreach ($psr4 as $dirs) {
			foreach ((array) $dirs as $dir) {
				$real = realpath((string) $dir);
				if ($real !== false && str_starts_with($real . '/', $pkgDir . '/')) {
					$baseDirs[] = $real;
				}
			}
		}
		$orphans  = [];
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($pkgDir, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $info) {
			if ($info->getExtension() !== 'php') {
				continue;
			}
			$abs = (string) $info->getRealPath();
			$rel = 'vendor/' . $pkg . '/' . ltrim(str_replace($pkgDir, '', $abs), '/');
			if (isset($classmapPaths[ $abs ]) || isset($filesAutoload[ $abs ])) {
				continue;
			}
			if ($this->coveredByPsr4($abs, $baseDirs)) {
				continue;
			}
			$orphans[] = $rel;
		}
		return $orphans;
	}

	/**
	 * Файл в PSR-4-каталоге считается читаемым, только если объявляет class/interface/trait/enum:
	 * отдельный CLI-скрипт библиотеки без объявления autoload не загружает.
	 *
	 * @param list<string> $baseDirs
	 */
	private function coveredByPsr4(string $abs, array $baseDirs): bool
	{
		foreach ($baseDirs as $baseDir) {
			if (str_starts_with($abs, $baseDir . '/')) {
				$content = file_get_contents($abs);
				return $content !== false && preg_match(self::CLASS_DECLARATION, $content) === 1;
			}
		}
		return false;
	}
}

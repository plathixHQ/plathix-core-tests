<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/**
 * Контекст плагина по корню репозитория: слаг — имя главного файла (единственный `*.php` в корне
 * с заголовком `Plugin Name:`). Единственный владелец этих различий Free и PRO для всех гейтов.
 */
final class PluginContext
{
	private function __construct(
		public readonly string $root,
		public readonly string $slug,
		public readonly string $keysOwnerFile,
		public readonly string $versionConstant,
		public readonly bool $hasReadmeStableTag,
	) {
	}

	/**
	 * @throws \RuntimeException в корне нет главного файла плагина
	 */
	public static function detect(string $root): self
	{
		$files = glob(rtrim($root, '/') . '/*.php');
		foreach ($files === false ? [] : $files as $file) {
			$head = (string) @file_get_contents($file, false, null, 0, 8192);
			if (preg_match('/^\s*\*\s*Plugin Name:/m', $head) === 1) {
				$slug = basename($file, '.php');
				// Free держит единственного владельца ключей кэша; у PRO его нет, второй не создаётся.
				// PRO не на WP.org: у него нет `Stable tag`, это решение продукта, а не факт файловой системы.
				$isFree = $slug === 'plathix';
				return new self(
					rtrim($root, '/'),
					$slug,
					$isFree ? 'src/Infrastructure/Keys.php' : '',
					$isFree ? 'PLATHIX_VERSION' : 'PLATHIX_PRO_VERSION',
					$isFree
				);
			}
		}
		throw new \RuntimeException('не найден главный файл плагина (нет *.php с заголовком "Plugin Name:") в ' . $root);
	}

	public function mainFile(): string
	{
		return $this->slug . '.php';
	}
}

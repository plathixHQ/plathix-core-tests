<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/**
 * Контекст плагина по корню репозитория: слаг — имя главного файла (единственный `*.php` в корне
 * с заголовком `Plugin Name:`); различия продукта — данные его профиля `bin/product-profile.json`
 * (`keys_owner_file` — нет ключа: владельца ключей нет; `version_constant`, `readme_stable_tag` — нет ключа: null);
 * состав поставки — файл `bin/zip-profile.json` того же продукта. Пакет не содержит знаний о конкретных продуктах.
 */
final class PluginContext
{
	private function __construct(
		public readonly string $root,
		public readonly string $slug,
		public readonly string $keysOwnerFile,
		public readonly ?string $versionConstant = null,
		public readonly ?bool $readmeStableTag = null,
		/** @var array<string,mixed> `bin/zip-profile.json`: состав поставки (пути, роли, разрешённые каталоги) */
		public readonly array $zip = [],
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
				$slug    = basename($file, '.php');
				$profile = json_decode((string) @file_get_contents(rtrim($root, '/') . '/bin/product-profile.json'), true);
				$owner   = is_array($profile) && is_string($profile['keys_owner_file'] ?? null) ? $profile['keys_owner_file'] : '';
				$const   = is_array($profile) && is_string($profile['version_constant'] ?? null) && $profile['version_constant'] !== '' ? $profile['version_constant'] : null;
				$stable  = is_array($profile) && is_bool($profile['readme_stable_tag'] ?? null) ? $profile['readme_stable_tag'] : null;
				$zipData = json_decode((string) @file_get_contents(rtrim($root, '/') . '/bin/zip-profile.json'), true);
				$zip     = is_array($zipData) ? $zipData : [];
				return new self(rtrim($root, '/'), $slug, $owner, $const, $stable, $zip);
			}
		}
		throw new \RuntimeException('не найден главный файл плагина (нет *.php с заголовком "Plugin Name:") в ' . $root);
	}

	public function mainFile(): string
	{
		return $this->slug . '.php';
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\I18nCatalog;

/** Настройки переводов репозитория из `bin/build-i18n.config.json` (единственный владелец домена и списка локалей). */
final class Config
{
	/**
	 * @param list<string>                $locales
	 * @param list<string>                $sourcePaths  откуда `make-pot` берёт строки
	 * @param list<string>                $excludePaths что `make-pot` пропускает
	 * @param array<string,list<string>>  $bundleMap    бандл JS → префиксы исходников, чьи переводы в него сливаются
	 */
	private function __construct(
		public readonly string $textDomain,
		public readonly array $locales,
		public readonly array $sourcePaths = [],
		public readonly array $excludePaths = [],
		public readonly ?string $wpCliLocal = null,
		public readonly array $bundleMap = [],
	) {
	}

	/**
	 * @throws \RuntimeException конфига нет или в нём нет нужных ключей
	 */
	public static function load(string $root): self
	{
		$file = rtrim($root, '/') . '/bin/build-i18n.config.json';
		if (! is_file($file)) {
			throw new \RuntimeException('bin/build-i18n.config.json is missing in ' . $root);
		}
		$data    = json_decode((string) file_get_contents($file), true);
		$domain  = is_array($data) ? ( $data['text_domain'] ?? null ) : null;
		$locales = is_array($data) ? ( $data['locales'] ?? null ) : null;
		if (! is_string($domain) || $domain === '' || ! is_array($locales) || $locales === []) {
			throw new \RuntimeException('в ' . $file . ' нет text_domain или locales');
		}
		$list = static fn (mixed $v): array => is_array($v) ? array_values(array_map('strval', $v)) : [];
		$map  = [];
		foreach (is_array($data['bundle_map'] ?? null) ? $data['bundle_map'] : [] as $bundle => $prefixes) {
			$map[ (string) $bundle ] = $list($prefixes);
		}
		$local = $data['wp_cli_local'] ?? null;
		return new self(
			$domain,
			array_values(array_map('strval', $locales)),
			$list($data['source_paths'] ?? null),
			$list($data['exclude_paths'] ?? null),
			is_string($local) && $local !== '' ? $local : null,
			$map
		);
	}
}

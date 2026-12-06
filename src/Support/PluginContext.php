<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/**
 * Plugin context by repository root: the slug is the name of the main file (the only `*.php` in the root
 * with a `Plugin Name:` header); product-specific differences come from its `bin/product-profile.json` profile
 * (`keys_owner_file` — missing key: no key owner; `version_constant`, `readme_stable_tag` — missing key: null);
 * the package contents come from the same product's `bin/zip-profile.json` and the PHP directories come from its `composer.json` autoload. The package contains no knowledge of specific products.
 */
final class PluginContext
{
	private function __construct(
		public readonly string $root,
		public readonly string $slug,
		public readonly string $keysOwnerFile,
		public readonly ?string $versionConstant = null,
		public readonly ?bool $readmeStableTag = null,
		/** @var array<string,mixed> `bin/zip-profile.json`: package contents (paths, roles, allowed directories) */
		public readonly array $zip = [],
		/** @var list<string> directories the product's own `composer.json` autoloads PHP from (`autoload.psr-4`), relative to the root */
		public readonly array $autoloadDirs = [],
	) {
	}

	/**
	 * @throws \RuntimeException the root contains no main plugin file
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
				return new self(rtrim($root, '/'), $slug, $owner, $const, $stable, $zip, self::autoloadDirs(rtrim($root, '/')));
			}
		}
		throw new \RuntimeException('main plugin file not found (no *.php with a "Plugin Name:" header) in ' . $root);
	}

	/**
	 * Directories of the product's PHP code: the PSR-4 roots of its `composer.json`. The product already declares them for the
	 * autoloader, so nothing here is a list of ours that could drift from it.
	 *
	 * @return list<string>
	 */
	private static function autoloadDirs(string $root): array
	{
		$composer = json_decode((string) @file_get_contents($root . '/composer.json'), true);
		$psr4     = is_array($composer) && is_array($composer['autoload']['psr-4'] ?? null) ? $composer['autoload']['psr-4'] : [];
		$dirs     = [];
		foreach ($psr4 as $paths) {
			foreach ((array) $paths as $p) {
				$p = trim((string) $p, '/ ');
				if ($p !== '' && ! str_starts_with($p, 'vendor/') && is_dir($root . '/' . $p)) {
					$dirs[] = $p;
				}
			}
		}
		return array_values(array_unique($dirs));
	}

	public function mainFile(): string
	{
		return $this->slug . '.php';
	}
}

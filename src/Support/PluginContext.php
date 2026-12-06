<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/**
 * Plugin context by repository root: the slug is the name of the main file (the only `*.php` in the root
 * with a `Plugin Name:` header); product-specific differences come from its `bin/product-profile.json` profile
 * (`keys_owner_file` — missing key: no key owner; `version_constant`, `readme_stable_tag` — missing key: null);
 * the package contents come from the same product's `bin/zip-profile.json`; `mutation` is the profile key of the mutation tools. The package contains no knowledge of specific products.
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
		/** @var array<string,mixed> the `mutation` key of `bin/product-profile.json`: what the mutation tools may know about the product */
		public readonly array $mutation = [],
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
				$mutation = is_array($profile) && is_array($profile['mutation'] ?? null) ? $profile['mutation'] : [];
				return new self(rtrim($root, '/'), $slug, $owner, $const, $stable, $zip, $mutation);
			}
		}
		throw new \RuntimeException('main plugin file not found (no *.php with a "Plugin Name:" header) in ' . $root);
	}

	public function mainFile(): string
	{
		return $this->slug . '.php';
	}
}

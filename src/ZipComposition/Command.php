<?php

declare(strict_types=1);

namespace Plathix\DevBin\ZipComposition;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\PluginContext;

/**
 * Distribution composition gate: `verify-zip-composition <repository root> <zip>`.
 *
 * Checks the completed ZIP against the product distribution composition profile (`bin/zip-profile.json`) and the repository's `composer.lock`:
 *   1. blocked paths (`blocked_paths`, regular expressions relative to the plugin root) and roles (`dev_only_dirs`,
 *      `build_only_paths`): they must not be present in the ZIP — a final safeguard in case the input filter fails;
 *   2. required files (`required_files`) and patterns (`required_patterns`);
 *   3. allow list: each file must be exact (`allowed_files`), under an allowed directory (`allowed_dirs`), or runtime vendor
 *      (`vendor/composer/`, `vendor/autoload.php`, `vendor/<package>/` for packages from `composer.lock`) — everything else is a leak;
 *   4. `assets/js` contains no empty JS files, and contains at least one when `assets_js_required` is enabled.
 * All findings are printed; exit codes: 0 — clean; 1 — findings exist; 2 — cannot verify reliably (arguments, missing profile or
 * its `zip` section, missing ZIP, invalid regular expression).
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 2) {
			fwrite($err, "Usage: verify-zip-composition <repository root> <zip>\n");
			return 2;
		}
		[ $root, $artifact ] = $args;
		try {
			$ctx = PluginContext::detect($root);
			if ($ctx->zip === []) {
				throw new \RuntimeException('distribution composition profile missing: bin/zip-profile.json');
			}
			$entries = $this->entries($artifact);
			$rules   = $this->rules($ctx, rtrim($root, '/'));
		} catch (\RuntimeException $e) {
			fwrite($err, 'verify-zip-composition: ' . $e->getMessage() . "\n");
			return 2;
		}

		$prefix = $ctx->slug . '/';
		$files  = [];
		$bad    = [];
		foreach ($entries as $entry) {
			if (! str_starts_with($entry, $prefix)) {
				$bad[] = "ARTIFACT LEAK: '{$entry}' is outside the plugin directory '{$ctx->slug}/'";
				continue;
			}
			$rel = substr($entry, strlen($prefix));
			if ($rel === '' || str_ends_with($rel, '/')) {
				continue;
			}
			$files[ $rel ] = true;
		}

		foreach (array_keys($files) as $rel) {
			foreach ($rules['blocked'] as $re) {
				if (preg_match($re, $rel) === 1) {
					$bad[] = "ARTIFACT LEAK: '{$prefix}{$rel}' matches the blocked path {$re}";
				}
			}
			foreach (array_merge($rules['dev_only'], $rules['build_only']) as $role) {
				if ($rel === $role || str_starts_with($rel, $role . '/')) {
					$bad[] = "ARTIFACT LEAK: '{$prefix}{$rel}' has the build/dev-only role '{$role}'";
				}
			}
			if (! $this->allowed($rel, $rules)) {
				$bad[] = "ARTIFACT LEAK: '{$prefix}{$rel}' is not in the shipped ZIP's allow list (whitelist gate) — a dev/build file: add it to the build excludes (bin/build-profile.json); a shipped file: add it to the allow list (bin/zip-profile.json)";
			}
		}
		foreach ($rules['required_files'] as $file) {
			if (! isset($files[ $file ])) {
				$bad[] = "ARTIFACT INCOMPLETE: required file missing: {$prefix}{$file}";
			}
		}
		foreach ($rules['required_patterns'] as $re) {
			if (array_filter(array_keys($files), static fn (string $rel): bool => preg_match($re, $rel) === 1) === []) {
				$bad[] = "ARTIFACT INCOMPLETE: no file matches the required pattern {$re}";
			}
		}
		$js = array_values(array_filter(array_keys($files), static fn (string $rel): bool => preg_match('~^assets/js/[^/]+\.js$~', $rel) === 1));
		if ($rules['js_required'] && $js === []) {
			$bad[] = "EMPTY ASSETS: {$prefix}assets/js/*.js is missing from the archive entirely";
		}
		foreach ($this->emptyJs($artifact, $prefix, $js) as $rel) {
			$bad[] = "EMPTY JS: zero-byte JS bundle in the archive: {$prefix}{$rel}";
		}

		foreach (array_values(array_unique($bad)) as $line) {
			fwrite($err, $line . "\n");
		}
		return $bad === [] ? 0 : 1;
	}

	/**
	 * @return list<string>
	 * @throws \RuntimeException
	 */
	private function entries(string $artifact): array
	{
		$zip = new \ZipArchive();
		if (! is_file($artifact) || $zip->open($artifact) !== true) {
			throw new \RuntimeException("artifact could not be opened: {$artifact}");
		}
		$names = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$names[] = (string) $zip->getNameIndex($i);
		}
		$zip->close();
		return $names;
	}

	/**
	 * @param list<string> $paths
	 * @return list<string> paths of empty files
	 */
	private function emptyJs(string $artifact, string $prefix, array $paths): array
	{
		$zip = new \ZipArchive();
		$zip->open($artifact);
		$empty = [];
		foreach ($paths as $rel) {
			$stat = $zip->statName($prefix . $rel);
			if (is_array($stat) && $stat['size'] === 0) {
				$empty[] = $rel;
			}
		}
		$zip->close();
		return $empty;
	}

	/**
	 * @return array{blocked:list<string>,dev_only:list<string>,build_only:list<string>,required_files:list<string>,required_patterns:list<string>,allowed_files:list<string>,allowed_dirs:list<string>,vendor:list<string>,js_required:bool}
	 * @throws \RuntimeException
	 */
	private function rules(PluginContext $ctx, string $root): array
	{
		$list = static fn (string $key): array => is_array($ctx->zip[ $key ] ?? null) ? array_values(array_map('strval', $ctx->zip[ $key ])) : [];
		$regex = static function (string $re): string {
			$full = '~' . str_replace('~', '\~', $re) . '~';
			if (@preg_match($full, '') === false) {
				throw new \RuntimeException("invalid regular expression in profile: {$re}");
			}
			return $full;
		};
		$lock   = json_decode((string) @file_get_contents($root . '/composer.lock'), true);
		$vendor = [];
		foreach (is_array($lock) && is_array($lock['packages'] ?? null) ? $lock['packages'] : [] as $pkg) {
			if (is_array($pkg) && is_string($pkg['name'] ?? null)) {
				$vendor[] = 'vendor/' . $pkg['name'] . '/';
			}
		}
		return [
			'blocked'           => array_map($regex, $list('blocked_paths')),
			'dev_only'          => $list('dev_only_dirs'),
			'build_only'        => $list('build_only_paths'),
			'required_files'    => $list('required_files'),
			'required_patterns' => array_map($regex, $list('required_patterns')),
			'allowed_files'     => $list('allowed_files'),
			'allowed_dirs'      => $list('allowed_dirs'),
			'vendor'            => $vendor,
			'js_required'       => ( $ctx->zip['assets_js_required'] ?? false ) === true,
		];
	}

	/** @param array{allowed_files:list<string>,allowed_dirs:list<string>,vendor:list<string>} $rules */
	private function allowed(string $rel, array $rules): bool
	{
		if (in_array($rel, $rules['allowed_files'], true) || $rel === 'vendor/autoload.php' || str_starts_with($rel, 'vendor/composer/')) {
			return true;
		}
		foreach (array_merge($rules['allowed_dirs'], $rules['vendor']) as $dir) {
			if (str_starts_with($rel, $dir)) {
				return true;
			}
		}
		return false;
	}
}

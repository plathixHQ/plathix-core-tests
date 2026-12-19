<?php

declare(strict_types=1);

namespace Plathix\DevBin\ReleaseVersion;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\PluginContext;

/**
 * Version gate for the built artifact: `verify-release-version <repository root> <zip|stage directory> X.Y.Z`.
 *
 * The artifact version must be clean, with no build suffix: the `Version:` header in the main file, the version line at
 * the product's version place and, if the product has a readme for WordPress.org, `Stable tag:` must equal `X.Y.Z`; the readme
 * must be no larger than 10000 bytes (Plugin Handbook requirement: a file larger than 10k may result in errors). The version
 * place (`version_place`: file and line template) and whether `Stable tag` exists come from the product profile
 * (`bin/product-profile.json`). Exit codes: 0 — clean; 1 — mismatch; 2 — cannot verify reliably
 * (bad arguments, missing profile or artifact, missing required file).
 */
final class Command implements Runnable
{
	private const README_LIMIT = 10000;

	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 3 || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+\z/', $args[2]) !== 1) {
			fwrite($err, "Usage: verify-release-version <repository root> <zip|stage directory> X.Y.Z\n");
			return 2;
		}
		[ $root, $artifact, $version ] = $args;
		try {
			$ctx = PluginContext::detect($root);
			if ($ctx->versionPlace === null || $ctx->readmeStableTag === null) {
				throw new \RuntimeException('bin/product-profile.json lacks version_place or readme_stable_tag');
			}
			$place = $ctx->versionPlace;
			$read = $this->reader($artifact, $ctx->slug);
			$main = $read($ctx->mainFile());
			$held = $read($place->file);
			$readme = $ctx->readmeStableTag ? $read('readme.txt') : null;
		} catch (\RuntimeException $e) {
			fwrite($err, 'verify-release-version: ' . $e->getMessage() . "\n");
			return 2;
		}

		$bad   = [];
		$clean = preg_quote($version, '/');
		if (preg_match('/^ \* Version:[ \t]*' . $clean . '[ \t]*$/m', $main) !== 1) {
			$bad[] = "Version in {$ctx->mainFile()} does not equal the clean '{$version}' (timestamp junk?)";
		}
		if (! str_contains($held, $place->render($version))) {
			$bad[] = "the version in {$place->describe()} does not equal the clean '{$version}'";
		}
		if ($readme !== null) {
			if (preg_match('/^Stable tag:[ \t]*' . $clean . '[ \t]*$/m', $readme) !== 1) {
				$bad[] = "Stable tag in readme.txt does not equal the clean '{$version}'";
			}
			if (strlen($readme) > self::README_LIMIT) {
				$bad[] = 'readme.txt exceeds ' . self::README_LIMIT . ' bytes (' . strlen($readme) . ") — Plugin Handbook: 'having a file larger than 10k may result in errors'";
			}
		}
		foreach ($bad as $line) {
			fwrite($err, $line . "\n");
		}
		return $bad === [] ? 0 : 1;
	}

	/**
	 * @return callable(string):string artifact file contents by relative path
	 * @throws \RuntimeException artifact could not be opened
	 */
	private function reader(string $artifact, string $slug): callable
	{
		if (is_dir($artifact)) {
			return static function (string $rel) use ($artifact): string {
				$text = @file_get_contents(rtrim($artifact, '/') . '/' . $rel);
				if ($text === false) {
					throw new \RuntimeException("file {$rel} not found in directory");
				}
				return $text;
			};
		}
		$zip = new \ZipArchive();
		if (! is_file($artifact) || $zip->open($artifact) !== true) {
			throw new \RuntimeException("artifact could not be opened: {$artifact}");
		}
		return static function (string $rel) use ($zip, $slug, $artifact): string {
			$text = $zip->getFromName($slug . '/' . $rel);
			if ($text === false) {
				throw new \RuntimeException("file {$slug}/{$rel} not found in archive {$artifact}");
			}
			return $text;
		};
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\ArtifactAuthenticity;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\PluginContext;
use Plathix\DevBin\Support\Reprint;
use Plathix\DevBin\Support\Process;
use Plathix\DevBin\Support\TreeFiles;

/**
 * Artifact authenticity gate: `verify-artifact-authenticity <repository root> <artifact directory> --version=X.Y.Z`.
 *
 * Compares each file in the built tree not with the tree itself (it is the result of the same process, so the check would be
 * circular), but with a reference from `git HEAD`: a git-tracked file must match the blob after comments are stripped
 * (`core-bin strip-comments`); only a known transformation for a specific path is allowed — the injected version (the main
 * file header, the line at the profile's `version_place`, `Stable tag`, according to the product profile); when `scoper` is
 * enabled, `src/**.php` files are compared with the blob processed through `php-scoper` in an isolated directory, and the
 * same transformations apply to them. An untracked file is allowed
 * only if it is in the generated file list (`generated_paths` from the distribution profile plus runtime vendor from
 * `composer.lock`). Trailing line endings are not compared (as with the original). All discrepancies are printed.
 * Exit codes: 0 — authentic; 1 — discrepancies; 2 — the check cannot be performed reliably (arguments, missing profile,
 * git, comment stripper, or scoper).
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		$version = null;
		$pos     = [];
		foreach ($args as $arg) {
			if (str_starts_with($arg, '--version=')) {
				$version = substr($arg, 10);
			} else {
				$pos[] = $arg;
			}
		}
		if (count($pos) !== 2 || $version === null || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+\z/', $version) !== 1) {
			fwrite($err, "Usage: verify-artifact-authenticity <repository root> <artifact directory> --version=X.Y.Z\n");
			return 2;
		}
		[ $root, $artifact ] = $pos;
		$root     = rtrim($root, '/');
		$artifact = rtrim($artifact, '/');
		$work     = sys_get_temp_dir() . '/plx-authenticity-' . bin2hex(random_bytes(5));
		try {
			if (! is_dir($artifact)) {
				throw new \RuntimeException("artifact directory not found: {$artifact}");
			}
			$ctx = PluginContext::detect($root);
			if ($ctx->versionPlace === null || $ctx->readmeStableTag === null) {
				throw new \RuntimeException('bin/product-profile.json does not contain version_place or readme_stable_tag');
			}
			mkdir($work, 0700);
			$expected = Reprint::expectedTree($root, $work);
			$scoped   = ( $ctx->zip['scoper'] ?? false ) === true ? Reprint::scopedSrc($root, $expected, $work) : null;
			$bad      = $this->compare($root, $artifact, $expected, $scoped, $ctx, $version);
		} catch (\RuntimeException $e) {
			fwrite($err, 'verify-artifact-authenticity: ' . $e->getMessage() . "\n");
			return 2;
		} finally {
			TreeFiles::remove($work);
		}
		foreach (array_slice($bad, 0, 50) as $line) {
			fwrite($err, 'ARTIFACT AUTHENTICITY: ' . $line . "\n");
		}
		return $bad === [] ? 0 : 1;
	}

	/**
	 * @return list<string> discrepancies
	 */
	private function compare(string $root, string $artifact, string $expected, ?string $scoped, PluginContext $ctx, string $version): array
	{
		$tracked  = array_flip(array_filter(explode("\0", Process::run([ 'git', '-C', $root, 'ls-files', '-z' ])['output'])));
		$allowed  = $this->generatedPaths($ctx, $root);
		$rules    = $this->rules($ctx, $version);
		$bad      = [];
		foreach (TreeFiles::listAll($artifact) as $rel) {
			$actual = (string) file_get_contents($artifact . '/' . $rel);
			if (isset($tracked[ $rel ])) {
				$reference = $scoped !== null && str_starts_with($rel, 'src/') && str_ends_with($rel, '.php') ? $scoped . '/' . $rel : $expected . '/' . $rel;
				if (! is_file($reference)) {
					$bad[] = $scoped !== null && str_starts_with($reference, $scoped)
						? "the scoper re-run did not produce the expected file '{$rel}' — the check is impossible."
						: "could not read the git blob for tracked path '{$rel}' from {$root} (HEAD).";
					continue;
				}
				$blob = (string) file_get_contents($reference);
				if (rtrim($actual, "\n") === rtrim($blob, "\n")) {
					continue;
				}
				// The version is injected into the scoped tree too: a product may keep it in a class under src/.
				foreach ($rules[ $rel ] ?? [] as [ $pattern, $replacement ]) {
					if (rtrim($actual, "\n") === rtrim($this->replacePerLine($blob, $pattern, $replacement), "\n")) {
						continue 2;
					}
				}
				$bad[] = "the content of '{$rel}' in the artifact does not match the expected reference and is not covered by a known transformation";
				continue;
			}
			foreach ($allowed as $path) {
				if ($rel === $path || str_starts_with($rel, $path . '/')) {
					continue 2;
				}
			}
			$bad[] = "path '{$rel}' is not tracked in git ({$root}) and is not in the generated allowlist — its provenance is not established.";
		}
		return $bad;
	}

	/** @return list<string> */
	private function generatedPaths(PluginContext $ctx, string $root): array
	{
		$paths = is_array($ctx->zip['generated_paths'] ?? null) ? array_values(array_map('strval', $ctx->zip['generated_paths'])) : [];
		$paths = array_merge($paths, [ 'vendor/composer', 'vendor/autoload.php' ]);
		$lock  = json_decode((string) @file_get_contents($root . '/composer.lock'), true);
		foreach (is_array($lock) && is_array($lock['packages'] ?? null) ? $lock['packages'] : [] as $pkg) {
			if (is_array($pkg) && is_string($pkg['name'] ?? null)) {
				$paths[] = 'vendor/' . $pkg['name'];
			}
		}
		return $paths;
	}

	/**
	 * Known transformations for specific paths: the version injected during the build.
	 *
	 * @return array<string,list<array{0:string,1:string}>>
	 */
	private function rules(PluginContext $ctx, string $version): array
	{
		$place = $ctx->versionPlace;
		$rules = [ $ctx->mainFile() => [ [ '/^( \* Version:[ \t]*).*$/', '${1}' . $version ] ] ];
		if ($place !== null) {
			// preg_replace reads `$` and `\\` in a replacement as references: the rendered line is escaped for it.
			$rules[ $place->file ][] = [ $place->pattern('[^\s\'"]+'), addcslashes($place->render($version), '\\$') ];
		}
		if ($ctx->readmeStableTag === true) {
			$rules['readme.txt'] = [ [ '/^(Stable tag:[ \t]*).*$/', '${1}' . $version ] ];
		}
		return $rules;
	}

	/** Like `sed s///` without `g`: the first match on each line. */
	private function replacePerLine(string $text, string $pattern, string $replacement): string
	{
		$lines = explode("\n", $text);
		foreach ($lines as $i => $line) {
			$lines[ $i ] = (string) preg_replace($pattern, $replacement, $line, 1);
		}
		return implode("\n", $lines);
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\WpCliCommands;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\PluginContext;

/**
 * CLI `verify-wp-cli-commands <repository root> <zip>`: WP-CLI subcommands in the built distribution match the source.
 *
 * The build strips comments, while WP-CLI reads the subcommand name from the docblock (`@subcommand`) at runtime: a stripped
 * docblock silently renames the subcommand. One independent resolver parses both sides (it does not call the stripping code):
 * the repository's `src/` and the archive's `<slug>/src/`.
 * Exit codes: 0 — lists match; 1 — they differ (lines missing from either side are printed); 2 — cannot determine
 * (the source has no subcommands, the archive cannot be opened, or the plugin cannot be detected).
 */
final class ZipCommand implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 2) {
			fwrite($err, "Usage: verify-wp-cli-commands <repository root> <zip>\n");
			return 2;
		}
		[ $root, $artifact ] = $args;
		$root    = rtrim($root, '/');
		$extract = null;
		try {
			$slug   = PluginContext::detect($root)->slug;
			$source = ( new Resolver() )->resolve($root . '/src')['lines'];
			if ($source === []) {
				throw new \RuntimeException("there are no WP-CLI subcommands in {$root}/src — nothing to compare");
			}
			$extract = $this->extractSources($artifact, $slug . '/src/');
			$built   = ( new Resolver() )->resolve($extract)['lines'];
		} catch (\RuntimeException $e) {
			fwrite($err, 'verify-wp-cli-commands: ' . $e->getMessage() . "\n");
			return 2;
		} finally {
			if ($extract !== null) {
				$this->remove($extract);
			}
		}
		$lost  = array_values(array_diff($source, $built));
		$extra = array_values(array_diff($built, $source));
		if ($lost === [] && $extra === []) {
			fwrite($out, 'verify-wp-cli-commands: ' . count($source) . " subcommand(s), the archive matches the source\n");
			return 0;
		}
		fwrite($err, "BLOCKED: WP-CLI subcommands in {$artifact} differ from the source (a docblock lost in the build renames a subcommand):\n");
		foreach ($lost as $line) {
			fwrite($err, "  - {$line}\n");
		}
		foreach ($extra as $line) {
			fwrite($err, "  + {$line}\n");
		}
		return 1;
	}

	/** Extract archive PHP files matching `<prefix>**` into a temporary directory; the directory is the distribution source tree root. */
	private function extractSources(string $artifact, string $prefix): string
	{
		$zip = new \ZipArchive();
		if (! is_file($artifact) || $zip->open($artifact) !== true) {
			throw new \RuntimeException("archive cannot be opened: {$artifact}");
		}
		$dir = sys_get_temp_dir() . '/plx-wp-cli-zip-' . bin2hex(random_bytes(6));
		try {
			$found = 0;
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$name = (string) $zip->getNameIndex($i);
				if (! str_starts_with($name, $prefix) || ! str_ends_with($name, '.php') || str_contains($name, '..')) {
					continue;
				}
				$target = $dir . '/' . substr($name, strlen($prefix));
				if (! is_dir(dirname($target)) && ! mkdir(dirname($target), 0777, true) && ! is_dir(dirname($target))) {
					throw new \RuntimeException("directory was not created: {$target}");
				}
				$text = $zip->getFromIndex($i);
				if ($text === false || file_put_contents($target, $text) === false) {
					throw new \RuntimeException("file was not extracted: {$name}");
				}
				++$found;
			}
		} finally {
			$zip->close();
		}
		if ($found === 0) {
			$this->remove($dir);
			throw new \RuntimeException("the archive contains no PHP files under {$prefix}");
		}
		return $dir;
	}

	private function remove(string $dir): void
	{
		if (! is_dir($dir)) {
			return;
		}
		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($it as $info) {
			if ($info instanceof \SplFileInfo) {
				$info->isDir() ? rmdir($info->getPathname()) : unlink($info->getPathname());
			}
		}
		rmdir($dir);
	}
}

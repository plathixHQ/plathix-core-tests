<?php

declare(strict_types=1);

namespace Plathix\DevBin\OrphanVendor;

use Plathix\DevBin\Runnable;

/**
 * Mechanical check that “every .php file inside a prod vendor package is reachable through composer autoload”:
 * `find-orphan-vendor-files <build directory> <classmap.php> <psr4.php> <installed.json> <package>...`.
 *
 * Prints one line `vendor/<package>/<path>` per file without a reader; empty output means everything is covered.
 * Found files do not affect the exit code (the caller decides whether to fail); exit code 2 means the input
 * files were not found or cannot be read (the check cannot be performed reliably).
 * There are no exact-path exceptions: they are not added until the first confirmed live finding.
 */
final class Command implements Runnable
{
	/**
	 * Packages with their own non-composer loading: the gate cannot see which files are loaded manually and would
	 * produce dozens of false findings, so the package is skipped entirely.
	 *
	 * @var array<string,string>
	 */
	private const NON_COMPOSER_PACKAGES = [
		'woocommerce/action-scheduler' => 'own require-based bootstrap (action-scheduler.php), not composer autoload — see scoper.inc.php',
	];

	private const CLASS_DECLARATION = '/^\s*(abstract\s+|final\s+)?(class|interface|trait|enum)\s+/mi';

	public function run(array $args, $out, $err): int
	{
		if (count($args) < 4) {
			fwrite($err, "Usage: find-orphan-vendor-files <build directory> <classmap.php> <psr4.php> <installed.json> [<package>...]\n");
			return 2;
		}
		[ $stageDir, $classmapFile, $psr4File, $installedFile ] = $args;
		$packages = array_slice($args, 4);
		if (! is_file($classmapFile) || ! is_file($psr4File) || ! is_file($installedFile)) {
			fwrite($err, "find-orphan-vendor-files: one of the input files was not found\n");
			return 2;
		}
		$classmap  = require $classmapFile;
		$psr4      = require $psr4File;
		$installed = json_decode((string) file_get_contents($installedFile), true);
		if (! is_array($classmap) || ! is_array($psr4) || ! is_array($installed)) {
			fwrite($err, "find-orphan-vendor-files: failed to parse the input files\n");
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
	 * A file in a PSR-4 directory is considered readable only if it declares class/interface/trait/enum:
	 * an autoload declaration does not load a library's standalone CLI script.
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

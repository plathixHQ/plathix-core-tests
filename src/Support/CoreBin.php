<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/**
 * The door to the `core-bin` package (build and release, JS on node). The package is included in the product as an npm dev
 * dependency under the name `plathix-core-bin`; it is searched for via the CORE_BIN variable, then by Node's own resolution
 * from the product root (`require.resolve`: the product's node_modules, or the NODE_PATH a launcher sets when the product's
 * tools are installed elsewhere), then next to this repository (`../core-bin`, developer layout). A command resolves to a file only through the package's own command map (`package.json` → `bin`): a command the
 * package does not declare, or whose file is missing, is refused here instead of failing later as "file not found" at run time.
 * The only place where the lookup and the name-to-file rule are defined; nobody builds `bin/<name>.js` by hand.
 */
final class CoreBin
{
	private const PACKAGE = 'plathix-core-bin';

	/** @throws \RuntimeException package not found */
	public static function packageDir(?string $productRoot = null): string
	{
		$candidates = [ (string) getenv('CORE_BIN') ];
		if ($productRoot !== null) {
			$candidates[] = self::resolvedFrom($productRoot);
		}
		$candidates[] = dirname(__DIR__, 3) . '/core-bin';
		foreach ($candidates as $i => $dir) {
			if ($dir === '' || ! is_file($dir . '/package.json')) {
				continue;
			}
			$name = self::manifest($dir)['name'] ?? null;
			if ($name === self::PACKAGE) {
				return $dir;
			}
			if ($i === 0) {
				// An explicit CORE_BIN that is some other package is a misconfiguration, not a reason to fall back quietly.
				throw new \RuntimeException('CORE_BIN=' . $dir . ' is not the ' . self::PACKAGE . ' package (name: ' . var_export($name, true) . ')');
			}
		}
		throw new \RuntimeException('core-bin package not found (CORE_BIN, Node resolution of ' . self::PACKAGE . ' from the product, ../core-bin)');
	}

	/** @throws \RuntimeException package not found, or the command is not declared by it */
	public static function script(string $name, ?string $productRoot = null): string
	{
		return self::scriptIn(self::packageDir($productRoot), $name);
	}

	/**
	 * The file of command `$name` in the package at `$packageDir` (also a copy of the package, e.g. a mutated one).
	 *
	 * @throws \RuntimeException the package declares no such command, or its file is missing
	 */
	public static function scriptIn(string $packageDir, string $name): string
	{
		$manifest = self::manifest($packageDir);
		$file     = is_array($manifest['bin'] ?? null) ? ( $manifest['bin'][ $name ] ?? null ) : null;
		if (! is_string($file)) {
			$version = is_string($manifest['version'] ?? null) ? $manifest['version'] : '?';
			throw new \RuntimeException("core-bin {$version} at {$packageDir} has no command '{$name}' (package.json → bin)");
		}
		$path = $packageDir . '/' . ltrim(preg_replace('~^\./~', '', $file) ?? $file, '/');
		if (! is_file($path)) {
			throw new \RuntimeException("core-bin command '{$name}' is declared but its file is missing: {$path}");
		}
		return $path;
	}

	/** The package directory Node resolves from $productRoot; '' when Node or the package is not there. */
	private static function resolvedFrom(string $productRoot): string
	{
		$found = Process::runSplit(
			[ 'node', '-p', "require('path').dirname(require.resolve('" . self::PACKAGE . "/package.json'))" ],
			rtrim($productRoot, '/')
		);

		return $found['code'] === 0 ? trim($found['stdout']) : '';
	}

	/** @return array<string,mixed> the package's `package.json`, empty when unreadable */
	private static function manifest(string $packageDir): array
	{
		$data = json_decode((string) @file_get_contents($packageDir . '/package.json'), true);
		return is_array($data) ? $data : [];
	}
}

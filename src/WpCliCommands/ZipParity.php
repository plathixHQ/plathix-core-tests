<?php

declare(strict_types=1);

namespace Plathix\DevBin\WpCliCommands;

use Plathix\DevBin\Support\CoreBin;
use Plathix\DevBin\Support\Process;
use Plathix\DevBin\Support\TreeFiles;

/**
 * Every WP-CLI subcommand from `src/Modules/Cli` of PRO survives the comment-stripping pipeline that the
 * release ZIP goes through: the list of subcommands from the sources matches the list from the real built archive
 * (`build-zip <repository> test` of core-bin, the same build the product runs).
 */
final class ZipParity
{
	public function __construct(private readonly Resolver $resolver = new Resolver())
	{
	}

	/**
	 * The list of subcommands from the archive built in `$repo`.
	 *
	 * @param string|null $coreBin a core-bin package directory to build with (a mutated copy); the product's own by default
	 * @return list<string>
	 * @throws \RuntimeException the build or the unpacking failed
	 */
	public function listFromBuiltZip(string $repo, string $freeRoot, ?string $coreBin = null): array
	{
		$script = $coreBin === null ? CoreBin::script('build-zip', $repo) : CoreBin::scriptIn($coreBin, 'build-zip');
		// The build runs as the product runs it: on the built Free it stands on, with that installation's tools first on PATH
		// (build-assets → wp-scripts), as the product's own launcher gives them. The build's own checks (the artifact
		// authenticity reprint) find core-bin via CORE_BIN: a mutated copy is the whole toolchain.
		$env = [
			'PLATHIX_FREE_DIR' => $freeRoot,
			'PATH'             => $freeRoot . '/node_modules/.bin' . PATH_SEPARATOR . (string) getenv('PATH'),
		];
		if ($coreBin !== null) {
			$env['CORE_BIN'] = $coreBin;
		}
		$build = Process::run([ 'node', $script, $repo, 'test' ], $repo, $env);
		if ($build['code'] !== 0) {
			throw new \RuntimeException('build-zip failed: ' . substr($build['output'], -2000));
		}
		if (preg_match('/^LATEST=(.+)$/m', $build['output'], $m) !== 1 || ! is_file(trim($m[1]))) {
			throw new \RuntimeException('no build artifact reported by build-zip (LATEST=)');
		}
		$zipPath = trim($m[1]);
		$extract = sys_get_temp_dir() . '/plx-zip-extract-' . bin2hex(random_bytes(5));
		mkdir($extract, 0777, true);
		try {
			$zip = new \ZipArchive();
			if ($zip->open($zipPath) !== true || ! $zip->extractTo($extract)) {
				throw new \RuntimeException('archive not unpacked: ' . $zipPath);
			}
			$zip->close();
			return $this->resolver->resolve($extract . '/plathix-pro/src/Modules/Cli')['lines'];
		} finally {
			TreeFiles::remove($extract);
		}
	}

	/**
	 * A copy of the core-bin package (it has no dependencies: `bin/`, `src/`, `php/`, `package.json`), so that the
	 * mutation below never touches the package the products use.
	 *
	 * @throws \RuntimeException the copy was not created
	 */
	public function copyCoreBin(string $repo, string $dest): string
	{
		$source = CoreBin::packageDir($repo);
		foreach ([ 'bin', 'src', 'php', 'package.json' ] as $part) {
			$copy = Process::run([ 'cp', '-R', $source . '/' . $part, $dest . '/' . $part ]);
			if ($copy['code'] !== 0) {
				throw new \RuntimeException('core-bin copy not created: ' . trim($copy['output']));
			}
		}
		return $dest;
	}

	/**
	 * Disables the WP-CLI docblock guard in the copy of core-bin: the function returns `false` at once.
	 *
	 * @throws \RuntimeException the mutation anchor was not found — the mutation cannot be counted as applied
	 */
	public function disableDocblockProtection(string $coreBinCopy): void
	{
		$file = $coreBinCopy . '/php/comment-strip.php';
		$text = (string) file_get_contents($file);
		$new  = preg_replace('/(function bzc_is_wp_cli_doc\(\?string \$class, \?string \$method\): bool \{)/', "$1\n   return false;", $text, 1, $count);
		if ($new === null || $count !== 1) {
			throw new \RuntimeException('mutation anchor not found in ' . $file);
		}
		file_put_contents($file, $new);
	}
}

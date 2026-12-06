<?php

declare(strict_types=1);

namespace Plathix\DevBin\WpCliCommands;

use Plathix\DevBin\Support\Process;
use Plathix\DevBin\Support\TreeFiles;

/**
 * Every WP-CLI subcommand from `src/Modules/Cli` of PRO survives the comment-stripping pipeline that the
 * release ZIP goes through: the list of subcommands from the sources matches the list from the real built archive
 * (`bin/build-pro-zip.sh test` of the PRO repository). The build stays a script of the repository; here it is called.
 */
final class ZipParity
{
	public function __construct(private readonly Resolver $resolver = new Resolver())
	{
	}

	/**
	 * The list of subcommands from the archive built in `$repo`.
	 *
	 * @return list<string>
	 * @throws \RuntimeException the build or the unpacking failed
	 */
	public function listFromBuiltZip(string $repo, string $freeRoot): array
	{
		$build = Process::run(
			[ 'bash', 'bin/build-pro-zip.sh', 'test' ],
			$repo,
			[ 'PLATHIX_FREE_DIR' => $freeRoot, 'WP_CLI_BIN' => $freeRoot . '/bin/wp-cli-local' ]
		);
		if ($build['code'] !== 0) {
			throw new \RuntimeException('build-pro-zip.sh failed: ' . substr($build['output'], -2000));
		}
		$zipPath = $repo . '/builds/plathix-pro-latest-test.zip';
		if (! is_file($zipPath)) {
			throw new \RuntimeException('no build artifact: ' . $zipPath);
		}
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
	 * An isolated copy of the repository by the rules of its own copy helper; `bin/` is added explicitly, because
	 * it is not in git.
	 *
	 * @throws \RuntimeException the copy was not created
	 */
	public function copyRepo(string $repo, string $dest): void
	{
		$script = 'ROOT_DIR="$1"; source "$ROOT_DIR/bin/lib/test-repo-copy.sh"; TEST_REPO_COPY_BUILD_TOOLS+=(bin); copy_repo_for_test "$2" --own-git';
		$run    = Process::run([ 'bash', '-c', $script, 'copy', $repo, $dest ], $repo);
		if ($run['code'] !== 0) {
			throw new \RuntimeException('repository copy not created: ' . trim($run['output']));
		}
	}

	/**
	 * Disables the WP-CLI docblock guard in the copy's build library: the function returns `false` at once.
	 *
	 * @throws \RuntimeException the mutation anchor was not found — the mutation cannot be counted as applied
	 */
	public function disableDocblockProtection(string $copy): void
	{
		$file = $copy . '/bin/lib/build-zip-common.sh';
		$text = (string) file_get_contents($file);
		$new  = preg_replace('/(function bzc_is_wp_cli_doc\(\?string \$class, \?string \$method\): bool \{)/', "$1\n   return false;", $text, 1, $count);
		if ($new === null || $count !== 1) {
			throw new \RuntimeException('mutation anchor not found in ' . $file);
		}
		file_put_contents($file, $new);
	}
}

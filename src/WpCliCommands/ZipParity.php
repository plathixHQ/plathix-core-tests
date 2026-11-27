<?php

declare(strict_types=1);

namespace Plathix\DevBin\WpCliCommands;

use Plathix\DevBin\Support\Process;

/**
 * Каждая подкоманда WP-CLI из `src/Modules/Cli` PRO переживает конвейер вырезания комментариев, через который идёт
 * релизный ZIP: список подкоманд из исходников совпадает со списком из настоящего собранного архива
 * (`bin/build-pro-zip.sh test` репозитория PRO). Сборка остаётся скриптом репозитория; здесь она вызывается.
 */
final class ZipParity
{
	public function __construct(private readonly Resolver $resolver = new Resolver())
	{
	}

	/**
	 * Список подкоманд из архива, собранного в `$repo`.
	 *
	 * @return list<string>
	 * @throws \RuntimeException сборка или распаковка не удались
	 */
	public function listFromBuiltZip(string $repo, string $freeRoot): array
	{
		$build = Process::run(
			[ 'bash', 'bin/build-pro-zip.sh', 'test' ],
			$repo,
			[ 'PLATHIX_FREE_DIR' => $freeRoot, 'WP_CLI_BIN' => $freeRoot . '/bin/wp-cli-local' ]
		);
		if ($build['code'] !== 0) {
			throw new \RuntimeException('build-pro-zip.sh не выполнен: ' . substr($build['output'], -2000));
		}
		$zipPath = $repo . '/builds/plathix-pro-latest-test.zip';
		if (! is_file($zipPath)) {
			throw new \RuntimeException('нет артефакта сборки: ' . $zipPath);
		}
		$extract = sys_get_temp_dir() . '/plx-zip-extract-' . bin2hex(random_bytes(5));
		mkdir($extract, 0777, true);
		try {
			$zip = new \ZipArchive();
			if ($zip->open($zipPath) !== true || ! $zip->extractTo($extract)) {
				throw new \RuntimeException('архив не распакован: ' . $zipPath);
			}
			$zip->close();
			return $this->resolver->resolve($extract . '/plathix-pro/src/Modules/Cli')['lines'];
		} finally {
			$this->removeTree($extract);
		}
	}

	/**
	 * Изолированная копия репозитория по правилам его же помощника копирования; `bin/` добавляется явно, потому что
	 * в git он не лежит.
	 *
	 * @throws \RuntimeException копия не создана
	 */
	public function copyRepo(string $repo, string $dest): void
	{
		$script = 'ROOT_DIR="$1"; source "$ROOT_DIR/bin/lib/test-repo-copy.sh"; TEST_REPO_COPY_BUILD_TOOLS+=(bin); copy_repo_for_test "$2" --own-git';
		$run    = Process::run([ 'bash', '-c', $script, 'copy', $repo, $dest ], $repo);
		if ($run['code'] !== 0) {
			throw new \RuntimeException('копия репозитория не создана: ' . trim($run['output']));
		}
	}

	/**
	 * Выключает защиту докблоков WP-CLI в библиотеке сборки копии: функция сразу возвращает `false`.
	 *
	 * @throws \RuntimeException якорь мутации не найден — мутацию нельзя считать применённой
	 */
	public function disableDocblockProtection(string $copy): void
	{
		$file = $copy . '/bin/lib/build-zip-common.sh';
		$text = (string) file_get_contents($file);
		$new  = preg_replace('/(function bzc_is_wp_cli_doc\(\?string \$class, \?string \$method\): bool \{)/', "$1\n   return false;", $text, 1, $count);
		if ($new === null || $count !== 1) {
			throw new \RuntimeException('якорь мутации не найден в ' . $file);
		}
		file_put_contents($file, $new);
	}

	private function removeTree(string $dir): void
	{
		foreach (scandir($dir) ?: [] as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}
			$path = $dir . '/' . $item;
			is_dir($path) && ! is_link($path) ? $this->removeTree($path) : unlink($path);
		}
		rmdir($dir);
	}
}

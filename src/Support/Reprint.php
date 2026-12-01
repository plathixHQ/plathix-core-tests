<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/**
 * Эталон для сверки поставки с исходниками: файлы `git HEAD`, очищенные от комментариев (`core-bin strip-comments`),
 * и `src/**.php`, прогнанные через php-scoper в изолированном каталоге. Единственный владелец этой подготовки: ею
 * пользуются проверка подлинности артефакта и проверка устойчивости `phpcs:ignore` к репринту.
 */
final class Reprint
{
	/**
	 * Эталон: файлы `git HEAD` (с вырезанными комментариями, если `$strip`).
	 *
	 * @throws \RuntimeException
	 */
	public static function expectedTree(string $root, string $work, bool $strip = true): string
	{
		$tree = $work . '/expected';
		mkdir($tree, 0700);
		$archive = Process::run([ 'sh', '-c', 'git -C "$1" archive HEAD | tar -x -C "$2"', 'sh', $root, $tree ]);
		if ($archive['code'] !== 0) {
			throw new \RuntimeException('не удалось выгрузить git HEAD: ' . trim($archive['output']));
		}
		if ($strip) {
			$run = Process::run([ 'node', CoreBin::script('strip-comments', $root), $tree, '--autoload=' . $root . '/vendor/autoload.php' ]);
			if ($run['code'] !== 0) {
				throw new \RuntimeException('вырезание комментариев эталона не удалось: ' . trim($run['output']));
			}
		}
		return $tree;
	}

	/**
	 * `src/**.php` эталона, прогнанные через php-scoper (и снова очищенные от комментариев, если `$strip`).
	 *
	 * @throws \RuntimeException
	 */
	public static function scopedSrc(string $root, string $expected, string $work, bool $strip = true): string
	{
		// php-scoper читает --config относительно своей рабочей папки: путь должен быть абсолютным, даже если корень задан как `.`.
		$root   = (string) realpath($root);
		$bin    = $root . '/tools/vendor/bin/php-scoper';
		$config = $root . '/scoper.inc.php';
		if (! is_file($bin) || ! is_file($config) || ! is_dir($root . '/vendor/enshrined')) {
			throw new \RuntimeException('для сверки src нужны tools/vendor/bin/php-scoper, scoper.inc.php и vendor/enshrined — сверка невозможна');
		}
		$in  = $work . '/scoper-in';
		$out = $work . '/scoper-out';
		mkdir($in . '/vendor', 0700, true);
		$copy = Process::run([ 'cp', '-aL', $root . '/vendor/enshrined', $in . '/vendor/enshrined' ]);
		if ($copy['code'] !== 0 || ! is_dir($expected . '/src')) {
			throw new \RuntimeException('не удалось подготовить вход php-scoper');
		}
		$copySrc = Process::run([ 'cp', '-a', $expected . '/src', $in . '/src' ]);
		if ($copySrc['code'] !== 0) {
			throw new \RuntimeException('не удалось подготовить src для php-scoper');
		}
		$run = Process::run([ $bin, 'add-prefix', '--config=' . $config, '--working-dir=' . $in, '--output-dir=' . $out, '--force', '--quiet' ]);
		if ($run['code'] !== 0) {
			throw new \RuntimeException('повторный запуск php-scoper на git HEAD не удался — сверка src невозможна');
		}
		if ($strip) {
			$cut = Process::run([ 'node', CoreBin::script('strip-comments', $root), $out . '/src', '--autoload=' . $root . '/vendor/autoload.php' ]);
			if ($cut['code'] !== 0) {
				throw new \RuntimeException('вырезание комментариев результата php-scoper не удалось');
			}
		}
		return $out;
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\WpCliCommands;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\PluginContext;

/**
 * CLI `verify-wp-cli-commands <корень репозитория> <zip>`: подкоманды WP-CLI в собранной поставке те же, что в исходнике.
 *
 * Сборка вырезает комментарии, а WP-CLI берёт имя подкоманды из докблока (`@subcommand`) во время работы: срезанный
 * докблок переименовывает подкоманду молча. Обе стороны разбирает один независимый резолвер (он не зовёт код вырезания):
 * `src/` репозитория и `<slug>/src/` архива.
 * Выход: 0 — списки равны; 1 — расходятся (печатаются строки, которых нет с одной из сторон); 2 — судить нельзя
 * (в исходнике нет подкоманд, архив не открыт, не определён плагин).
 */
final class ZipCommand implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 2) {
			fwrite($err, "Usage: verify-wp-cli-commands <корень репозитория> <zip>\n");
			return 2;
		}
		[ $root, $artifact ] = $args;
		$root    = rtrim($root, '/');
		$extract = null;
		try {
			$slug   = PluginContext::detect($root)->slug;
			$source = ( new Resolver() )->resolve($root . '/src')['lines'];
			if ($source === []) {
				throw new \RuntimeException("в {$root}/src нет подкоманд WP-CLI — сравнивать нечего");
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

	/** PHP-файлы `<prefix>**` архива во временный каталог; каталог — корень дерева исходников поставки. */
	private function extractSources(string $artifact, string $prefix): string
	{
		$zip = new \ZipArchive();
		if (! is_file($artifact) || $zip->open($artifact) !== true) {
			throw new \RuntimeException("архив не открыт: {$artifact}");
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
					throw new \RuntimeException("каталог не создан: {$target}");
				}
				$text = $zip->getFromIndex($i);
				if ($text === false || file_put_contents($target, $text) === false) {
					throw new \RuntimeException("файл не распакован: {$name}");
				}
				++$found;
			}
		} finally {
			$zip->close();
		}
		if ($found === 0) {
			$this->remove($dir);
			throw new \RuntimeException("в архиве нет PHP-файлов под {$prefix}");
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

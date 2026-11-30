<?php

declare(strict_types=1);

namespace Plathix\DevBin\ReleaseVersion;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\PluginContext;

/**
 * Гейт версии в собранном артефакте: `verify-release-version <корень репозитория> <zip|каталог stage> X.Y.Z`.
 *
 * В артефакте версия — чистая, без хвоста сборки: заголовок `Version:` главного файла, константа версии
 * (`bootstrap`) и, если у продукта есть readme для WordPress.org, `Stable tag:` равны `X.Y.Z`; readme не больше 10000
 * байт (требование Plugin Handbook: файл крупнее 10k даёт ошибки). Какая константа и есть ли `Stable tag` — данные
 * профиля продукта (`bin/product-profile.json`). Выход: 0 — чисто; 1 — расхождение; 2 — честно проверить нельзя
 * (плохие аргументы, нет профиля или артефакта, нет нужного файла).
 */
final class Command implements Runnable
{
	private const README_LIMIT = 10000;

	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 3 || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+\z/', $args[2]) !== 1) {
			fwrite($err, "Usage: verify-release-version <корень репозитория> <zip|каталог stage> X.Y.Z\n");
			return 2;
		}
		[ $root, $artifact, $version ] = $args;
		try {
			$ctx = PluginContext::detect($root);
			if ($ctx->versionConstant === null || $ctx->readmeStableTag === null) {
				throw new \RuntimeException('в bin/product-profile.json нет version_constant или readme_stable_tag');
			}
			$read = $this->reader($artifact, $ctx->slug);
			$main = $read($ctx->mainFile());
			$boot = $read('includes/bootstrap.php');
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
		if (! str_contains($boot, "'{$ctx->versionConstant}', '{$version}'")) {
			$bad[] = "{$ctx->versionConstant} does not equal the clean '{$version}'";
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
	 * @return callable(string):string содержимое файла артефакта по относительному пути
	 * @throws \RuntimeException артефакт не открыт
	 */
	private function reader(string $artifact, string $slug): callable
	{
		if (is_dir($artifact)) {
			return static function (string $rel) use ($artifact): string {
				$text = @file_get_contents(rtrim($artifact, '/') . '/' . $rel);
				if ($text === false) {
					throw new \RuntimeException("в каталоге нет файла {$rel}");
				}
				return $text;
			};
		}
		$zip = new \ZipArchive();
		if (! is_file($artifact) || $zip->open($artifact) !== true) {
			throw new \RuntimeException("артефакт не открыт: {$artifact}");
		}
		return static function (string $rel) use ($zip, $slug, $artifact): string {
			$text = $zip->getFromName($slug . '/' . $rel);
			if ($text === false) {
				throw new \RuntimeException("в архиве {$artifact} нет файла {$slug}/{$rel}");
			}
			return $text;
		};
	}
}

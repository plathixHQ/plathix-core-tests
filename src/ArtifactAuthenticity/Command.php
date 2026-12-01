<?php

declare(strict_types=1);

namespace Plathix\DevBin\ArtifactAuthenticity;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\CoreBin;
use Plathix\DevBin\Support\PluginContext;
use Plathix\DevBin\Support\Process;
use Plathix\DevBin\Support\TreeFiles;

/**
 * Гейт подлинности артефакта: `verify-artifact-authenticity <корень репозитория> <каталог артефакта> --version=X.Y.Z`.
 *
 * Сверяет каждый файл собранного дерева не с самим деревом (оно — результат того же процесса, сверка была бы
 * замкнутой), а с эталоном из `git HEAD`: файл, отслеживаемый git, должен совпасть с блобом после вырезания комментариев
 * (`core-bin strip-comments`); допустима только известная правка конкретного пути — проставленная версия (заголовок
 * главного файла, константа версии, `Stable tag`, по профилю продукта); файлы `src/**.php` при включённом `scoper` сверяются
 * с блобом, прогнанным через `php-scoper` в изолированном каталоге. Неотслеживаемый файл допустим только в списке
 * сгенерированного (`generated_paths` профиля состава поставки плюс runtime-vendor по `composer.lock`). Концевые переводы
 * строки не сравниваются (как у оригинала). Все расхождения печатаются.
 * Выход: 0 — подлинно; 1 — расхождения; 2 — честно проверить нельзя (аргументы, нет профиля, git, вырезателя, scoper).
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
			fwrite($err, "Usage: verify-artifact-authenticity <корень репозитория> <каталог артефакта> --version=X.Y.Z\n");
			return 2;
		}
		[ $root, $artifact ] = $pos;
		$root     = rtrim($root, '/');
		$artifact = rtrim($artifact, '/');
		$work     = sys_get_temp_dir() . '/plx-authenticity-' . bin2hex(random_bytes(5));
		try {
			if (! is_dir($artifact)) {
				throw new \RuntimeException("каталог артефакта не найден: {$artifact}");
			}
			$ctx = PluginContext::detect($root);
			if ($ctx->versionConstant === null || $ctx->readmeStableTag === null) {
				throw new \RuntimeException('в bin/product-profile.json нет version_constant или readme_stable_tag');
			}
			mkdir($work, 0700);
			$expected = $this->expectedTree($root, $work);
			$scoped   = ( $ctx->zip['scoper'] ?? false ) === true ? $this->scopedSrc($root, $expected, $work) : null;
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
	 * Эталон: файлы `git HEAD` с вырезанными комментариями.
	 *
	 * @throws \RuntimeException
	 */
	private function expectedTree(string $root, string $work): string
	{
		$tree = $work . '/expected';
		mkdir($tree, 0700);
		$archive = Process::run([ 'sh', '-c', 'git -C "$1" archive HEAD | tar -x -C "$2"', 'sh', $root, $tree ]);
		if ($archive['code'] !== 0) {
			throw new \RuntimeException('не удалось выгрузить git HEAD: ' . trim($archive['output']));
		}
		$strip = Process::run([ 'node', CoreBin::script('strip-comments', $root), $tree, '--autoload=' . $root . '/vendor/autoload.php' ]);
		if ($strip['code'] !== 0) {
			throw new \RuntimeException('вырезание комментариев эталона не удалось: ' . trim($strip['output']));
		}
		return $tree;
	}

	/**
	 * `src/**.php` эталона, прогнанные через php-scoper и снова очищенные от комментариев.
	 *
	 * @throws \RuntimeException
	 */
	private function scopedSrc(string $root, string $expected, string $work): string
	{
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
		$strip = Process::run([ 'node', CoreBin::script('strip-comments', $root), $out . '/src', '--autoload=' . $root . '/vendor/autoload.php' ]);
		if ($strip['code'] !== 0) {
			throw new \RuntimeException('вырезание комментариев результата php-scoper не удалось');
		}
		return $out;
	}

	/**
	 * @return list<string> расхождения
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
				if ($scoped === null || ! str_starts_with($reference, $scoped)) {
					foreach ($rules[ $rel ] ?? [] as [ $pattern, $replacement ]) {
						if (rtrim($actual, "\n") === rtrim($this->replacePerLine($blob, $pattern, $replacement), "\n")) {
							continue 2;
						}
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
	 * Известные правки конкретных путей: версия, проставленная при сборке.
	 *
	 * @return array<string,list<array{0:string,1:string}>>
	 */
	private function rules(PluginContext $ctx, string $version): array
	{
		$const = (string) $ctx->versionConstant;
		$rules = [
			$ctx->mainFile()         => [ [ '/^( \* Version:[ \t]*).*$/', '${1}' . $version ] ],
			'includes/bootstrap.php' => [ [ '/define\(\'' . preg_quote($const, '/') . '\', \'[^\']+\'\);/', "define('" . $const . "', '" . $version . "');" ] ],
		];
		if ($ctx->readmeStableTag === true) {
			$rules['readme.txt'] = [ [ '/^(Stable tag:[ \t]*).*$/', '${1}' . $version ] ];
		}
		return $rules;
	}

	/** Как `sed s///` без `g`: первое совпадение в каждой строке. */
	private function replacePerLine(string $text, string $pattern, string $replacement): string
	{
		$lines = explode("\n", $text);
		foreach ($lines as $i => $line) {
			$lines[ $i ] = (string) preg_replace($pattern, $replacement, $line, 1);
		}
		return implode("\n", $lines);
	}
}

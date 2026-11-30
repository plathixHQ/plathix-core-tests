<?php

declare(strict_types=1);

namespace Plathix\DevBin\ZipBuiltAssets;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\PluginContext;
use Plathix\DevBin\Support\Process;

/**
 * Гейт собранных ресурсов в поставке: `verify-zip-built-assets <корень репозитория> <zip>`.
 *
 * Что должно лежать в ZIP, определяется деревом репозитория, а не списком имён (новый файл проверяется без правки гейта).
 * Какие правила действуют у продукта — флаги `bin/zip-profile.json`:
 *   `webpack_entries_required` — каждая точка входа `webpack.config.js` даёт `assets/js/<имя>.js` или (CSS-only без
 *     пустого JS) `assets/css/<имя>.css`; список читает `node` из самого конфига (нет node, конфиг не читается или без
 *     точек входа — отказ, а не пропуск);
 *   `css_from_resources` — каждый файл `resources/css/*` есть как `assets/css/<файл>`;
 *   `static_img_required` — каждый файл `static/img/**` есть в ZIP под тем же путём.
 * Выход: 0 — чисто; 1 — чего-то не хватает; 2 — честно проверить нельзя.
 */
final class Command implements Runnable
{
	private const ENTRIES_JS = <<<'JS'
const path = require("path");
let cfg = require(path.resolve("webpack.config.js"));
if (typeof cfg === "function") cfg = cfg({}, { mode: "production" });
const out = new Set();
for (const c of (Array.isArray(cfg) ? cfg : [cfg])) {
  const e = c && c.entry;
  if (!e || typeof e !== "object" || Array.isArray(e)) { console.error("entry is not an object (function, string or array) — no list of names can be taken"); process.exit(3); }
  Object.keys(e).forEach((k) => out.add(k));
}
console.log([...out].sort().join("\n"));
JS;

	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 2) {
			fwrite($err, "Usage: verify-zip-built-assets <корень репозитория> <zip>\n");
			return 2;
		}
		[ $root, $artifact ] = $args;
		$root = rtrim($root, '/');
		try {
			$ctx = PluginContext::detect($root);
			if ($ctx->zip === []) {
				throw new \RuntimeException('нет профиля состава поставки bin/zip-profile.json');
			}
			$names = $this->names($artifact, $ctx->slug . '/');
			$want  = [];
			$bad   = [];
			if (( $ctx->zip['css_from_resources'] ?? false ) === true) {
				foreach ($this->filesIn($root . '/resources/css', false) as $file) {
					$want[ 'assets/css/' . $file ] = "required CSS missing: {$ctx->slug}/assets/css/{$file} (from resources/css)";
				}
			}
			if (( $ctx->zip['static_img_required'] ?? false ) === true) {
				foreach ($this->filesIn($root . '/static/img', true) as $file) {
					$want[ 'static/img/' . $file ] = "required image missing: {$ctx->slug}/static/img/{$file}";
				}
			}
			if (( $ctx->zip['webpack_entries_required'] ?? false ) === true) {
				$missing = [];
				foreach ($this->webpackEntries($root) as $entry) {
					if (! isset($names[ "assets/js/{$entry}.js" ]) && ! isset($names[ "assets/css/{$entry}.css" ])) {
						$missing[] = $entry;
					}
				}
				if ($missing !== []) {
					$bad[] = "ENTRY MISSING: a webpack entry has no file in the ZIP (neither {$ctx->slug}/assets/js/<entry>.js nor {$ctx->slug}/assets/css/<entry>.css): " . implode(' ', $missing);
				}
			}
		} catch (\RuntimeException $e) {
			fwrite($err, 'verify-zip-built-assets: ' . $e->getMessage() . "\n");
			return 2;
		}
		foreach ($want as $rel => $message) {
			if (! isset($names[ $rel ])) {
				$bad[] = $message;
			}
		}
		foreach ($bad as $line) {
			fwrite($err, $line . "\n");
		}
		return $bad === [] ? 0 : 1;
	}

	/**
	 * @return array<string,true> файлы поставки относительно каталога плагина
	 * @throws \RuntimeException
	 */
	private function names(string $artifact, string $prefix): array
	{
		$zip = new \ZipArchive();
		if (! is_file($artifact) || $zip->open($artifact) !== true) {
			throw new \RuntimeException("артефакт не открыт: {$artifact}");
		}
		$names = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = (string) $zip->getNameIndex($i);
			if (str_starts_with($name, $prefix) && ! str_ends_with($name, '/')) {
				$names[ substr($name, strlen($prefix)) ] = true;
			}
		}
		$zip->close();
		return $names;
	}

	/** @return list<string> файлы каталога (рекурсивно или только верхний уровень), отсортированы */
	private function filesIn(string $dir, bool $recursive): array
	{
		if (! is_dir($dir)) {
			return [];
		}
		$found = [];
		if ($recursive) {
			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $info) {
				if ($info->isFile()) {
					$found[] = substr($info->getPathname(), strlen($dir) + 1);
				}
			}
		} else {
			foreach (scandir($dir) ?: [] as $name) {
				if (is_file($dir . '/' . $name)) {
					$found[] = $name;
				}
			}
		}
		sort($found, SORT_STRING);
		return $found;
	}

	/**
	 * @return list<string>
	 * @throws \RuntimeException
	 */
	private function webpackEntries(string $root): array
	{
		$run = Process::run([ 'node', '-e', self::ENTRIES_JS ], $root);
		if ($run['code'] !== 0) {
			throw new \RuntimeException('ENTRY GATE: webpack.config.js was not read (' . ( trim($run['output']) ?: 'no output' ) . ') — fail-closed.');
		}
		$entries = array_values(array_filter(explode("\n", trim($run['output'])), static fn (string $e): bool => $e !== ''));
		if ($entries === []) {
			throw new \RuntimeException('ENTRY GATE: no entry found in webpack.config.js — fail-closed.');
		}
		return $entries;
	}
}

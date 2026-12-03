<?php

declare(strict_types=1);

namespace Plathix\DevBin\TreeSweep;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Process;

/**
 * CLI `check-tree-sweep <каталог> <правила.json[#/указатель]> [--allowlist=<файл>]`: проверка дерева по классам шаблонов. Поиск делает `rg`
 * (его выбор файлов — скрытые, `.gitignore` внутри дерева, двоичные — и есть контракт проверки), команда решает по каждому
 * классу сама: код выхода `rg` и непустой список совпадений вместе, построчный опт-аут, отказ при любом сбое поиска.
 *
 * Правила — данные вызывающего (шаблоны здесь не записаны): весь файл или его часть по JSON Pointer после `#`
 * (`профиль.json#/content_sweep` — правила живут в профиле продукта рядом с остальными его данными):
 *   { "globs":   { "<набор>": [ "<маска rg>" | "@<другой набор>", … ] },
 *     "classes": [ { "message": "<что найдено>", "pattern": "<регулярное выражение>", "globs": [ "<маска>" | "@<набор>", … ],
 *                    "pcre2": false, "ignore_case": false, "hidden": false, "no_ignore": false,
 *                    "opt_out": true, "limit": 0 } ] }
 * В масках `{root}` заменяется именем проверяемого каталога. `opt_out` — убрать совпадения, чья пара «путь от корня<TAB>текст
 * строки» есть в `--allowlist`; `limit` — сколько строк показать (0 — все), итог печатается всегда.
 * Выход: 0 — чисто; 1 — найдены совпадения (все классы проверяются до конца); 2 — судить нельзя (нет каталога или файлов в нём,
 * правила не прочитаны или пусты, нет `rg`, поиск завершился сбоем, список разрешённых строк не прочитан).
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		$allowFile = null;
		$plain     = [];
		foreach ($args as $arg) {
			if (str_starts_with($arg, '--allowlist=')) {
				$allowFile = substr($arg, strlen('--allowlist='));
			} else {
				$plain[] = $arg;
			}
		}
		if (count($plain) !== 2) {
			fwrite($err, "Usage: check-tree-sweep <каталог> <правила.json[#/указатель]> [--allowlist=<файл>]\n");
			return 2;
		}
		[ $dir, $rulesFile ] = $plain;
		$dir = rtrim($dir, '/');
		if (! is_dir($dir) || ! $this->hasFiles($dir)) {
			fwrite($err, "check-tree-sweep: в {$dir} нет файлов — проверять нечего, это не «чисто».\n");
			return 2;
		}
		try {
			$classes = $this->classes($rulesFile, basename($dir));
			$allow   = $allowFile === null ? [] : $this->allowlist($allowFile);
		} catch (\RuntimeException $e) {
			fwrite($err, 'check-tree-sweep: ' . $e->getMessage() . "\n");
			return 2;
		}
		$failed = false;
		foreach ($classes as $class) {
			try {
				// rg ищет из родителя дерева по имени корня: маски и пути вывода не зависят от каталога вызывающего (из соседнего
				// каталога rg прикладывал бы маски к `../<корень>/…`, и `**` их не покрывал — исключение молча переставало работать).
				$run = Process::runSplit($this->command($class, basename($dir)), dirname($dir));
			} catch (\RuntimeException $e) {
				fwrite($err, "check-tree-sweep: {$class['message']}: rg не запустился — " . $e->getMessage() . "\n");
				return 2;
			}
			if ($run['code'] === 1) {
				continue;
			}
			if ($run['code'] !== 0) {
				fwrite($err, "check-tree-sweep: {$class['message']}: поиск не выполнен (rg exit {$run['code']}): " . trim($run['stderr']) . "\n");
				return 2;
			}
			$hits = array_values(array_filter(explode("\n", $run['stdout']), static fn (string $l): bool => $l !== ''));
			if ($class['opt_out']) {
				$hits = $this->withoutAllowed($hits, basename($dir) . '/', $allow);
			}
			if ($hits === []) {
				continue;
			}
			$failed = true;
			fwrite($err, "BLOCKED: {$class['message']}:\n");
			$shown = $class['limit'] > 0 ? array_slice($hits, 0, $class['limit']) : $hits;
			foreach ($shown as $line) {
				fwrite($err, $line . "\n");
			}
			fwrite($err, '  (' . count($hits) . " line(s) total)\n");
		}
		return $failed ? 1 : 0;
	}

	/**
	 * @return list<array{message:string,pattern:string,globs:list<string>,pcre2:bool,ignore_case:bool,hidden:bool,no_ignore:bool,opt_out:bool,limit:int}>
	 * @throws \RuntimeException
	 */
	private function classes(string $file, string $root): array
	{
		$pointer = null;
		$hash    = strpos($file, '#/');
		if ($hash !== false) {
			$pointer = substr($file, $hash + 1);
			$file    = substr($file, 0, $hash);
		}
		$raw   = is_file($file) ? file_get_contents($file) : false;
		$rules = $raw === false ? null : json_decode($raw, true);
		if ($pointer !== null) {
			$rules = $this->at($rules, $pointer);
		}
		if (! is_array($rules) || ! is_array($rules['classes'] ?? null) || $rules['classes'] === []) {
			if ($pointer !== null) {
				$file .= '#' . $pointer;
			}
			throw new \RuntimeException("правила не прочитаны или в них нет классов: {$file}");
		}
		$sets   = is_array($rules['globs'] ?? null) ? $rules['globs'] : [];
		$result = [];
		foreach ($rules['classes'] as $i => $c) {
			if (! is_array($c) || ! is_string($c['message'] ?? null) || ! is_string($c['pattern'] ?? null) || $c['pattern'] === '') {
				throw new \RuntimeException("класс #{$i}: нужны строки message и pattern");
			}
			$result[] = [
				'message'     => $c['message'],
				'pattern'     => $c['pattern'],
				'globs'       => array_map(static fn (string $g): string => str_replace('{root}', $root, $g), $this->expand($c['globs'] ?? [], $sets, [])),
				'pcre2'       => ( $c['pcre2'] ?? false ) === true,
				'ignore_case' => ( $c['ignore_case'] ?? false ) === true,
				'hidden'      => ( $c['hidden'] ?? false ) === true,
				'no_ignore'   => ( $c['no_ignore'] ?? false ) === true,
				'opt_out'     => ( $c['opt_out'] ?? true ) === true,
				'limit'       => is_int($c['limit'] ?? null) ? max(0, $c['limit']) : 0,
			];
		}
		return $result;
	}

	/**
	 * Часть документа по JSON Pointer (RFC 6901): `/a/b`, `~1` — `/`, `~0` — `~`. Нет такой части — null.
	 *
	 * @param  mixed $doc
	 * @return mixed
	 */
	private function at($doc, string $pointer)
	{
		foreach (array_slice(explode('/', $pointer), 1) as $token) {
			$key = str_replace([ '~1', '~0' ], [ '/', '~' ], $token);
			if (! is_array($doc) || ! array_key_exists($key, $doc)) {
				return null;
			}
			$doc = $doc[ $key ];
		}
		return $doc;
	}

	/**
	 * @param  mixed                     $globs
	 * @param  array<mixed>              $sets
	 * @param  list<string>              $seen
	 * @return list<string>
	 * @throws \RuntimeException
	 */
	private function expand($globs, array $sets, array $seen): array
	{
		if (! is_array($globs)) {
			throw new \RuntimeException('маски — список строк');
		}
		$result = [];
		foreach ($globs as $g) {
			if (! is_string($g)) {
				throw new \RuntimeException('маски — список строк');
			}
			if (! str_starts_with($g, '@')) {
				$result[] = $g;
				continue;
			}
			$name = substr($g, 1);
			if (! array_key_exists($name, $sets) || in_array($name, $seen, true)) {
				throw new \RuntimeException("набор масок {$g} не объявлен или ссылается сам на себя");
			}
			array_push($result, ...$this->expand($sets[ $name ], $sets, [ ...$seen, $name ]));
		}
		return $result;
	}

	/**
	 * @return array<string,true> пары «путь<TAB>текст»
	 * @throws \RuntimeException
	 */
	private function allowlist(string $file): array
	{
		$raw = is_file($file) ? file_get_contents($file) : false;
		if ($raw === false) {
			throw new \RuntimeException("список разрешённых строк не прочитан: {$file}");
		}
		$pairs = [];
		foreach (explode("\n", $raw) as $line) {
			if ($line !== '') {
				$pairs[ $line ] = true;
			}
		}
		return $pairs;
	}

	/**
	 * @param  list<string>        $hits строки `rg -n`: «путь:номер:текст»
	 * @param  array<string,true>  $allow
	 * @return list<string>
	 */
	private function withoutAllowed(array $hits, string $prefix, array $allow): array
	{
		if ($allow === []) {
			return $hits;
		}
		return array_values(array_filter($hits, static function (string $hit) use ($prefix, $allow): bool {
			if (preg_match('/:[0-9]+:/', $hit, $m, PREG_OFFSET_CAPTURE) !== 1) {
				return true;
			}
			$path = substr($hit, 0, $m[0][1]);
			$text = substr($hit, $m[0][1] + strlen($m[0][0]));
			if (str_starts_with($path, $prefix)) {
				$path = substr($path, strlen($prefix));
			}
			return ! isset($allow[ $path . "\t" . $text ]);
		}));
	}

	/**
	 * @param  array{pattern:string,globs:list<string>,pcre2:bool,ignore_case:bool,hidden:bool,no_ignore:bool} $class
	 * @return list<string>
	 */
	private function command(array $class, string $dir): array
	{
		$cmd = [ 'rg', '-n' ];
		foreach ([ 'pcre2' => '--pcre2', 'ignore_case' => '-i', 'hidden' => '--hidden', 'no_ignore' => '--no-ignore' ] as $flag => $opt) {
			if ($class[ $flag ]) {
				$cmd[] = $opt;
			}
		}
		$cmd[] = '--regexp=' . $class['pattern'];
		$cmd[] = $dir;
		foreach ($class['globs'] as $g) {
			$cmd[] = '--glob=' . $g;
		}
		return $cmd;
	}

	private function hasFiles(string $dir): bool
	{
		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
		foreach ($it as $file) {
			if ($file instanceof \SplFileInfo && $file->isFile()) {
				return true;
			}
		}
		return false;
	}
}

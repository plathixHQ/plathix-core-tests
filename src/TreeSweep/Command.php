<?php

declare(strict_types=1);

namespace Plathix\DevBin\TreeSweep;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Process;

/**
 * CLI `check-tree-sweep <directory> <rules.json[#/pointer]> [--allowlist=<file>]`: check the tree by pattern classes. Search is performed by `rg`
 * (its file selection — hidden files, `.gitignore` within the tree, binary files — is the verification contract), and the command decides for each
 * class itself: the `rg` exit code and a non-empty list of matches together, line-by-line opt-out, failure on any search error.
 *
 * Rules are caller-provided data (patterns are not recorded here): the entire file or a portion of it by JSON Pointer after `#`
 * (`profile.json#/content_sweep` — rules live in the product profile alongside its other data):
 *   { "globs":   { "<set>": [ "<rg glob>" | "@<another set>", … ] },
 *     "classes": [ { "message": "<what was found>", "pattern": "<regular expression>", "globs": [ "<glob>" | "@<set>", … ],
 *                    "pcre2": false, "ignore_case": false, "hidden": false, "no_ignore": false,
 *                    "opt_out": true, "limit": 0 } ] }
 * In globs, `{root}` is replaced with the name of the directory being checked. `opt_out` removes matches whose «path from root<TAB>line
 * text» pair is in `--allowlist`; `limit` is how many lines to show (0 — all), and the total is always printed.
 * Exit: 0 — clean; 1 — matches found (all classes are checked to completion); 2 — cannot determine (directory or files are missing,
 * rules were not read or are empty, `rg` is missing, the search failed, or the allowed-lines list was not read).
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
			fwrite($err, "Usage: check-tree-sweep <directory> <rules.json[#/pointer]> [--allowlist=<file>]\n");
			return 2;
		}
		[ $dir, $rulesFile ] = $plain;
		$dir = rtrim($dir, '/');
		if (! is_dir($dir) || ! $this->hasFiles($dir)) {
			fwrite($err, "check-tree-sweep: {$dir} contains no files — there is nothing to check, so it is not ‘clean’.\n");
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
				// rg searches from the tree's parent by root name: globs and output paths do not depend on the caller's directory (from a sibling
				// directory, rg would apply globs to `../<root>/…`, and `**` would not cover them — the exclusion would silently stop working).
				$run = Process::runSplit($this->command($class, basename($dir)), dirname($dir));
			} catch (\RuntimeException $e) {
				fwrite($err, "check-tree-sweep: {$class['message']}: rg could not start — " . $e->getMessage() . "\n");
				return 2;
			}
			if ($run['code'] === 1) {
				continue;
			}
			if ($run['code'] !== 0) {
				fwrite($err, "check-tree-sweep: {$class['message']}: search failed (rg exit {$run['code']}): " . trim($run['stderr']) . "\n");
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
			throw new \RuntimeException("rules were not read or contain no classes: {$file}");
		}
		$sets   = is_array($rules['globs'] ?? null) ? $rules['globs'] : [];
		$result = [];
		foreach ($rules['classes'] as $i => $c) {
			if (! is_array($c) || ! is_string($c['message'] ?? null) || ! is_string($c['pattern'] ?? null) || $c['pattern'] === '') {
				throw new \RuntimeException("class #{$i}: message and pattern must be strings");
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
	 * Part of the document addressed by JSON Pointer (RFC 6901): `/a/b`, `~1` — `/`, `~0` — `~`. Missing part — null.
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
			throw new \RuntimeException('globs must be a list of strings');
		}
		$result = [];
		foreach ($globs as $g) {
			if (! is_string($g)) {
				throw new \RuntimeException('globs must be a list of strings');
			}
			if (! str_starts_with($g, '@')) {
				$result[] = $g;
				continue;
			}
			$name = substr($g, 1);
			if (! array_key_exists($name, $sets) || in_array($name, $seen, true)) {
				throw new \RuntimeException("glob set {$g} is not declared or references itself");
			}
			array_push($result, ...$this->expand($sets[ $name ], $sets, [ ...$seen, $name ]));
		}
		return $result;
	}

	/**
	 * @return array<string,true> «path<TAB>text» pairs
	 * @throws \RuntimeException
	 */
	private function allowlist(string $file): array
	{
		$raw = is_file($file) ? file_get_contents($file) : false;
		if ($raw === false) {
			throw new \RuntimeException("allowed-lines list was not read: {$file}");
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
	 * @param  list<string>        $hits `rg -n` lines: «path:number:text»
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

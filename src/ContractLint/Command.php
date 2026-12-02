<?php

declare(strict_types=1);

namespace Plathix\DevBin\ContractLint;

use Plathix\DevBin\Runnable;

/**
 * CLI `check-contract-lint <корень Канона> --mode=report|block` (замена `contract_lint.py`): структура секции
 * `## Document Contract` в `skills/`, `standards/`, `loops/`, `skeptics/` — обязательные поля по типу документа, единственное
 * значение `Canonical owner`, поле `Status` (для `deprecated` — `Replaced by`, для `historical` — раздел `## History`) и
 * существование файлов и якорей в относительных ссылках на `*.md`. Качество самих правил не оценивается — это ревью человека.
 * Файл `preamble.md` и вложенный `spec/` каталога в проверку не входят; символические ссылки разворачиваются.
 * Режим `report` всегда даёт 0; `block` — 1 при любом нарушении или документе без контракта. 2 — аргументы или нет каталогов.
 */
final class Command implements Runnable
{
	private const SUBDIRS = [ 'skills', 'standards', 'loops', 'skeptics' ];

	private const STANDARD_FIELDS = [ 'Owns', 'Does not own', 'Executed by' ];

	private const OTHER_FIELDS = [ 'Process owner', 'Knowledge sources', 'May define', 'Must not define' ];

	public function run(array $args, $out, $err): int
	{
		$mode = '';
		$root = null;
		foreach ($args as $arg) {
			if ($arg === '--mode=report' || $arg === '--mode=block') {
				$mode = substr($arg, 7);
			} elseif (str_starts_with($arg, '-') || $root !== null) {
				fwrite($err, "contract-lint: unknown argument '{$arg}'\n");
				return 2;
			} else {
				$root = rtrim($arg, '/');
			}
		}
		if ($mode === '' || $root === null) {
			fwrite($err, "Usage: check-contract-lint <корень Канона> --mode=report|block\n");
			return 2;
		}
		$base = $this->base($root);
		if (! is_dir($base)) {
			fwrite($err, "contract-lint: FATAL — {$base} not found.\n");
			return 2;
		}
		$violations = 0;
		$gaps       = 0;
		foreach ($this->files($base) as $file) {
			[ $found, $missing ] = $this->checkFile($file);
			foreach ($found as $line) {
				fwrite($out, "VIOLATION: {$line}\n");
			}
			foreach ($missing as $line) {
				fwrite($out, "INVENTORY-GAP: {$line}\n");
			}
			$violations += count($found);
			$gaps       += count($missing);
		}
		fwrite($out, "contract-lint ({$mode}): {$violations} structural violation(s), {$gaps} inventory gap(s).\n");
		return $mode === 'block' && ( $violations > 0 || $gaps > 0 ) ? 1 : 0;
	}

	/** Сам Канон (все четыре каталога рядом) либо `spec/skills` продукта. */
	private function base(string $root): string
	{
		$candidate = $root . '/spec/skills';
		if (is_dir($candidate)) {
			return $candidate;
		}
		foreach (self::SUBDIRS as $name) {
			if (! is_dir($root . '/' . $name)) {
				return $candidate;
			}
		}
		return $root;
	}

	/** @return list<string> */
	private function files(string $base): array
	{
		$found = [];
		foreach (self::SUBDIRS as $subdir) {
			$folder = $base . '/' . $subdir;
			if (is_dir($folder)) {
				$this->walk($folder, $folder . '/spec', $found);
			}
		}
		sort($found, SORT_STRING);
		return $found;
	}

	/** @param list<string> $found */
	private function walk(string $dir, string $skip, array &$found): void
	{
		if ($dir === $skip) {
			return;
		}
		foreach (scandir($dir) ?: [] as $name) {
			if ($name === '.' || $name === '..') {
				continue;
			}
			$path = $dir . '/' . $name;
			if (is_dir($path)) {
				$this->walk($path, $skip, $found);
			} elseif (str_ends_with($name, '.md') && $name !== 'preamble.md' && is_file($path)) {
				$found[] = $path;
			}
		}
	}

	/** @return list<string> */
	private function readLines(string $path): array
	{
		return explode("\n", (string) file_get_contents($path));
	}

	/**
	 * @return array{0:list<string>,1:list<string>} нарушения и пробелы инвентаризации одного файла
	 */
	private function checkFile(string $file): array
	{
		$lines = $this->readLines($file);
		$block = $this->contractBlock($lines);
		if ($block === []) {
			return [ [], [ "{$file}: no ## Document Contract section" ] ];
		}
		$text = implode("\n", $block);
		if (preg_match('/- Type: `([a-z]+)`/', $text, $m) !== 1) {
			return [ [ "{$file}: missing 'Type' field" ], [] ];
		}
		$kind       = $m[1];
		$violations = [];
		$yes        = 0;
		$no         = 0;
		foreach ($block as $line) {
			$yes += str_contains($line, '- Canonical owner: `yes`') ? 1 : 0;
			$no  += str_contains($line, '- Canonical owner: `no`') ? 1 : 0;
		}
		if ($yes === 0 && $no === 0) {
			$violations[] = "{$file}: missing 'Canonical owner' field";
		} elseif ($yes > 0 && $no > 0) {
			$violations[] = "{$file}: conflicting 'Canonical owner' — both yes and no declared";
		} elseif ($yes > 1 || $no > 1) {
			$violations[] = "{$file}: 'Canonical owner' declared more than once";
		}
		foreach ($kind === 'standard' ? self::STANDARD_FIELDS : self::OTHER_FIELDS as $field) {
			if (! str_contains($text, "- {$field}:")) {
				$violations[] = "{$file}: missing '{$field}' field (Type: {$kind})";
			}
		}
		if (preg_match('/- Status: `([a-z]+)`/', $text, $s) !== 1) {
			$violations[] = "{$file}: missing 'Status' field";
		} elseif ($s[1] === 'deprecated') {
			if (! str_contains($text, 'Replaced by')) {
				$violations[] = "{$file}: Status: deprecated without 'Replaced by'";
			}
		} elseif ($s[1] === 'historical') {
			if (! in_array('## History', $lines, true)) {
				$violations[] = "{$file}: Status: historical without '## History' section";
			}
		} elseif ($s[1] !== 'active') {
			$violations[] = "{$file}: invalid Status value '{$s[1]}' (expected active/deprecated/historical)";
		}
		return [ array_merge($violations, $this->brokenLinks($file, $lines)), [] ];
	}

	/**
	 * @param list<string> $lines
	 * @return list<string>
	 */
	private function contractBlock(array $lines): array
	{
		$block  = [];
		$inside = false;
		foreach ($lines as $line) {
			if ($line === '## Document Contract') {
				$inside  = true;
				$block[] = $line;
				continue;
			}
			if ($inside && preg_match('/^#+ /', $line) === 1) {
				break;
			}
			if ($inside) {
				$block[] = $line;
			}
		}
		return $block;
	}

	/**
	 * Ссылки `../../…` выходят за корень Канона (он подключён к продуктам символической ссылкой) — по одному дереву их не проверить.
	 *
	 * @param list<string> $lines
	 * @return list<string>
	 */
	private function brokenLinks(string $file, array $lines): array
	{
		$problems = [];
		$folder   = dirname($file);
		foreach ($lines as $line) {
			preg_match_all('/\]\(([^)]+\.md(#[^)]+)?)\)/', $line, $all, PREG_SET_ORDER);
			foreach ($all as $match) {
				$link = $match[1];
				if (str_starts_with($link, 'http://') || str_starts_with($link, 'https://')) {
					continue;
				}
				$hash   = strpos($link, '#');
				$target = $hash === false ? $link : substr($link, 0, $hash);
				$anchor = $hash === false ? '' : substr($link, $hash + 1);
				if ($target === '' || str_starts_with($target, '../../')) {
					continue;
				}
				$resolved = $folder . '/' . $target;
				if (! is_file($resolved)) {
					$problems[] = "{$file}: broken link target '{$target}'";
					continue;
				}
				if ($anchor !== '' && ! $this->hasAnchor($resolved, $anchor)) {
					$problems[] = "{$file}: broken anchor '#{$anchor}' in link to '{$target}'";
				}
			}
		}
		return $problems;
	}

	private function hasAnchor(string $path, string $anchor): bool
	{
		foreach ($this->readLines($path) as $heading) {
			if (preg_match('/^#+ .+/', $heading) === 1 && $this->slug($heading) === $anchor) {
				return true;
			}
		}
		return false;
	}

	private function slug(string $heading): string
	{
		$heading = strtolower((string) preg_replace('/^#+\s*/', '', $heading));
		$heading = (string) preg_replace('/[^a-z0-9 -]/', '', $heading);
		return (string) preg_replace('/\s+/', '-', $heading);
	}
}

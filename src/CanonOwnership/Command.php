<?php

declare(strict_types=1);

namespace Plathix\DevBin\CanonOwnership;

use Plathix\DevBin\Runnable;

/**
 * CLI проверки владения в Каноне (замена `test-canon-ownership.sh`): `check-canon-ownership <корень Канона>`.
 * Стандарты — единственные владельцы своих контрактов (`Type: standard`, `Canonical owner: yes`), скиллы владельцами
 * не являются и ссылаются на процессный документ; нет второго владельца одного контракта и нет нерешённого выбора в скиллах.
 * Выход: 0 — всё верно; 1 — есть нарушения (каждое с текстом); 2 — корень Канона не найден.
 */
final class Command implements Runnable
{
	private const STANDARDS = [ 'safe-delivery-standard', 'git-discipline-standard', 'spec-maintenance-standard', 'issue-final-report-standard' ];

	private const SKILLS = [ 'postwork-git-skill', 'github-issue-postwork-skill' ];

	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 1) {
			fwrite($err, "Usage: check-canon-ownership <корень Канона>\n");
			return 2;
		}
		$root = rtrim($args[0], '/');
		if (! is_dir($root . '/standards') || ! is_dir($root . '/skills') || ! is_dir($root . '/loops')) {
			fwrite($err, "check-canon-ownership: {$root} не корень Канона (нужны standards/, skills/, loops/)\n");
			return 2;
		}
		$fail = [];
		$has  = function (string $rel, string $regex) use ($root, &$fail): bool {
			$text = is_file($root . '/' . $rel) ? (string) file_get_contents($root . '/' . $rel) : null;
			if ($text === null) {
				$fail[] = "нет файла {$rel}";
				return false;
			}
			return preg_match($regex, $text) === 1;
		};
		$need = function (string $rel, string $regex, string $what) use ($has, &$fail, $root): void {
			if (is_file($root . '/' . $rel) && ! $has($rel, $regex)) {
				$fail[] = "{$rel}: нет {$what}";
			}
		};
		$exists = static fn (string $rel): bool => is_file($root . '/' . $rel);

		foreach (self::STANDARDS as $name) {
			$rel = "standards/{$name}.md";
			if (! $exists($rel)) {
				$fail[] = "нет файла {$rel}";
				continue;
			}
			$need($rel, '/^## Document Contract$/m', 'раздела Document Contract');
			$need($rel, '/- Type: `standard`/', 'Type: standard');
			$need($rel, '/- Canonical owner: `yes`/', 'Canonical owner: yes');
		}
		foreach (self::SKILLS as $name) {
			$rel = "skills/{$name}.md";
			if (! $exists($rel)) {
				$fail[] = "нет файла {$rel}";
				continue;
			}
			$need($rel, '/^## Document Contract$/m', 'раздела Document Contract');
			$need($rel, '/- Type: `skill`/', 'Type: skill');
			$need($rel, '/- Canonical owner: `no`/', 'Canonical owner: no');
			$need($rel, '/Process owner: `issue-resolution-loop\.md`/', 'Process owner: issue-resolution-loop.md');
			$need($rel, '/Knowledge sources:.*standards\//', 'Knowledge sources: standards/');
		}
		$safe = 'standards/safe-delivery-standard.md';
		$need($safe, '/^## Decision Routing$/m', 'раздела Decision Routing');
		$need($safe, '#Git finalization: `analyze-only` / `commit-local` / `commit-and-merge`#', 'строки Git finalization');
		$need($safe, '#Proof layer: `unit` / `integration` / `browser` / `stand` / `explicit-smoke`#', 'строки Proof layer');
		$need('skills/product-doc-skill.md', '#canonical doc-home value from `standards/safe-delivery-standard.md`#', 'ссылки на doc-home стандарта');
		$need('skills/postwork-git-skill.md', '#decision is owned by `standards/safe-delivery-standard.md`#', 'указания владельца решения');
		$need('skills/proof-authoring-skill.md', '#decision is owned by `standards/safe-delivery-standard.md`#', 'указания владельца решения');
		$need('loops/issue-resolution-loop.md', '/Process owner: this document owns the complete issue lifecycle/', 'Process owner');
		foreach ([ 'skills/proof-authoring-skill.md', 'skills/postwork-git-skill.md', 'skills/ui-verification-skill.md' ] as $rel) {
			if ($exists($rel) && $has($rel, '/Choose one primary layer|choose one of these outcomes yourself|Только если фичи-эталона.*реши/u')) {
				$fail[] = "{$rel}: в скилле остался нерешённый выбор политики";
			}
		}
		if (count($this->owners($root . '/standards')) < 4) {
			$fail[] = 'владельцев контракта (Canonical owner: yes) в standards/ меньше четырёх';
		}
		if (count($this->containing($root, '/Process owner: `issue-resolution-loop\.md`/')) < 2) {
			$fail[] = 'ссылок на Process owner: issue-resolution-loop.md меньше двух';
		}
		foreach ($fail as $line) {
			fwrite($err, 'FAIL: ' . $line . "\n");
		}
		if ($fail !== []) {
			fwrite($err, count($fail) . " ownership checks failed\n");
			return 1;
		}
		fwrite($out, "canon ownership: PASS\n");
		return 0;
	}

	/** @return list<string> */
	private function owners(string $dir): array
	{
		return $this->containing($dir, '/- Canonical owner: `yes`/');
	}

	/** @return list<string> */
	private function containing(string $dir, string $regex): array
	{
		$found = [];
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
			if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'md' && preg_match($regex, (string) file_get_contents($file->getPathname())) === 1) {
				$found[] = $file->getPathname();
			}
		}
		return $found;
	}
}

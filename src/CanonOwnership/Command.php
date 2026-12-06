<?php

declare(strict_types=1);

namespace Plathix\DevBin\CanonOwnership;

use Plathix\DevBin\Runnable;

/**
 * CLI of the ownership check in the Canon (replaces `test-canon-ownership.sh`): `check-canon-ownership <Canon root>`.
 * Standards are the only owners of their contracts (`Type: standard`, `Canonical owner: yes`); skills are not owners
 * and refer to the process document; one contract has no second owner and the skills hold no unresolved choice.
 * Exit: 0 all correct; 1 violations (each with a text); 2 the Canon root was not found.
 */
final class Command implements Runnable
{
	private const STANDARDS = [ 'safe-delivery-standard', 'git-discipline-standard', 'spec-maintenance-standard', 'issue-final-report-standard' ];

	private const SKILLS = [ 'postwork-git-skill', 'github-issue-postwork-skill' ];

	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 1) {
			fwrite($err, "Usage: check-canon-ownership <Canon root>\n");
			return 2;
		}
		$root = rtrim($args[0], '/');
		if (! is_dir($root . '/standards') || ! is_dir($root . '/skills') || ! is_dir($root . '/loops')) {
			fwrite($err, "check-canon-ownership: {$root} is not a Canon root (standards/, skills/, loops/ are required)\n");
			return 2;
		}
		$fail = [];
		$has  = function (string $rel, string $regex) use ($root, &$fail): bool {
			$text = is_file($root . '/' . $rel) ? (string) file_get_contents($root . '/' . $rel) : null;
			if ($text === null) {
				$fail[] = "missing file {$rel}";
				return false;
			}
			return preg_match($regex, $text) === 1;
		};
		$need = function (string $rel, string $regex, string $what) use ($has, &$fail, $root): void {
			if (is_file($root . '/' . $rel) && ! $has($rel, $regex)) {
				$fail[] = "{$rel}: missing {$what}";
			}
		};
		$exists = static fn (string $rel): bool => is_file($root . '/' . $rel);

		foreach (self::STANDARDS as $name) {
			$rel = "standards/{$name}.md";
			if (! $exists($rel)) {
				$fail[] = "missing file {$rel}";
				continue;
			}
			$need($rel, '/^## Document Contract$/m', 'section Document Contract');
			$need($rel, '/- Type: `standard`/', 'Type: standard');
			$need($rel, '/- Canonical owner: `yes`/', 'Canonical owner: yes');
		}
		foreach (self::SKILLS as $name) {
			$rel = "skills/{$name}.md";
			if (! $exists($rel)) {
				$fail[] = "missing file {$rel}";
				continue;
			}
			$need($rel, '/^## Document Contract$/m', 'section Document Contract');
			$need($rel, '/- Type: `skill`/', 'Type: skill');
			$need($rel, '/- Canonical owner: `no`/', 'Canonical owner: no');
			$need($rel, '/Process owner: `issue-resolution-loop\.md`/', 'Process owner: issue-resolution-loop.md');
			$need($rel, '/Knowledge sources:.*standards\//', 'Knowledge sources: standards/');
		}
		$safe = 'standards/safe-delivery-standard.md';
		$need($safe, '/^## Decision Routing$/m', 'section Decision Routing');
		$need($safe, '#Git finalization: `analyze-only` / `commit-local` / `commit-and-merge`#', 'line Git finalization');
		$need($safe, '#Proof layer: `unit` / `integration` / `browser` / `stand` / `explicit-smoke`#', 'line Proof layer');
		$need('skills/product-doc-skill.md', '#canonical doc-home value from `standards/safe-delivery-standard.md`#', 'reference to the doc-home of the standard');
		$need('skills/postwork-git-skill.md', '#decision is owned by `standards/safe-delivery-standard.md`#', 'pointer to the decision owner');
		$need('skills/proof-authoring-skill.md', '#decision is owned by `standards/safe-delivery-standard.md`#', 'pointer to the decision owner');
		$need('loops/issue-resolution-loop.md', '/Process owner: this document owns the complete issue lifecycle/', 'Process owner');
		foreach ([ 'skills/proof-authoring-skill.md', 'skills/postwork-git-skill.md', 'skills/ui-verification-skill.md' ] as $rel) {
			if ($exists($rel) && $has($rel, '/Choose one primary layer|choose one of these outcomes yourself|\x{0422}\x{043E}\x{043B}\x{044C}\x{043A}\x{043E} \x{0435}\x{0441}\x{043B}\x{0438} \x{0444}\x{0438}\x{0447}\x{0438}-\x{044D}\x{0442}\x{0430}\x{043B}\x{043E}\x{043D}\x{0430}.*\x{0440}\x{0435}\x{0448}\x{0438}/u')) {
				$fail[] = "{$rel}: the skill still has an unresolved policy choice";
			}
		}
		if (count($this->owners($root . '/standards')) < 4) {
			$fail[] = 'fewer than four contract owners (Canonical owner: yes) in standards/';
		}
		if (count($this->containing($root, '/Process owner: `issue-resolution-loop\.md`/')) < 2) {
			$fail[] = 'fewer than two references to Process owner: issue-resolution-loop.md';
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

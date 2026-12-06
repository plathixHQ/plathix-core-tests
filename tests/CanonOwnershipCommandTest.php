<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\CanonOwnership\Command;

/**
 * The ownership check on a fixture Canon: a correct one passes, every broken rule turns it red.
 */
final class CanonOwnershipCommandTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/plx-canon-' . bin2hex(random_bytes(4));
		foreach ([ 'standards', 'skills', 'loops' ] as $d) {
			mkdir($this->root . '/' . $d, 0700, true);
		}
		foreach ([ 'safe-delivery-standard', 'git-discipline-standard', 'spec-maintenance-standard', 'issue-final-report-standard' ] as $s) {
			$extra = $s === 'safe-delivery-standard' ? "\n## Decision Routing\nGit finalization: `analyze-only` / `commit-local` / `commit-and-merge`\nProof layer: `unit` / `integration` / `browser` / `stand` / `explicit-smoke`\n" : '';
			$this->put("standards/{$s}.md", "## Document Contract\n- Type: `standard`\n- Canonical owner: `yes`\n" . $extra);
		}
		foreach ([ 'postwork-git-skill', 'github-issue-postwork-skill' ] as $s) {
			$this->put("skills/{$s}.md", "## Document Contract\n- Type: `skill`\n- Canonical owner: `no`\nProcess owner: `issue-resolution-loop.md`\nKnowledge sources: standards/safe-delivery-standard.md\ndecision is owned by `standards/safe-delivery-standard.md`\n");
		}
		$this->put('skills/product-doc-skill.md', "canonical doc-home value from `standards/safe-delivery-standard.md`\n");
		$this->put('skills/proof-authoring-skill.md', "decision is owned by `standards/safe-delivery-standard.md`\n");
		$this->put('skills/ui-verification-skill.md', "ok\n");
		$this->put('loops/issue-resolution-loop.md', "Process owner: this document owns the complete issue lifecycle\n");
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->root);
	}

	private function put(string $rel, string $text): void
	{
		file_put_contents($this->root . '/' . $rel, $text);
	}

	/** @return array{0:int,1:string,2:string} */
	private function check(): array
	{
		return CommandRunner::run(new Command(), [ $this->root ]);
	}

	public function testACorrectCanonPasses(): void
	{
		[ $rc, $out ] = $this->check();
		self::assertSame(0, $rc);
		self::assertStringContainsString('canon ownership: PASS', $out);
	}

	public function testAStandardWithoutCanonicalOwnerIsRed(): void
	{
		$this->put('standards/git-discipline-standard.md', "## Document Contract\n- Type: `standard`\n- Canonical owner: `no`\n");
		[ $rc, , $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString('git-discipline-standard.md: missing Canonical owner: yes', $err);
		self::assertStringContainsString('fewer than four', $err);
	}

	public function testASkillThatClaimsOwnershipOrLacksTheProcessOwnerIsRed(): void
	{
		$this->put('skills/postwork-git-skill.md', "## Document Contract\n- Type: `skill`\n- Canonical owner: `yes`\n");
		[ $rc, , $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString('postwork-git-skill.md: missing Canonical owner: no', $err);
		self::assertStringContainsString('postwork-git-skill.md: missing Process owner', $err);
	}

	public function testMissingFilesAreReported(): void
	{
		unlink($this->root . '/standards/spec-maintenance-standard.md');
		[ $rc, , $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString('missing file standards/spec-maintenance-standard.md', $err);
	}

	public function testDecisionRoutingAndTheProcessOwnerLineAreRequired(): void
	{
		$this->put('standards/safe-delivery-standard.md', "## Document Contract\n- Type: `standard`\n- Canonical owner: `yes`\n");
		$this->put('loops/issue-resolution-loop.md', "nothing\n");
		[ $rc, , $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString('missing section Decision Routing', $err);
		self::assertStringContainsString('issue-resolution-loop.md: missing Process owner', $err);
	}

	public function testAnUnroutedPolicyChoiceInASkillIsRed(): void
	{
		$this->put('skills/proof-authoring-skill.md', "decision is owned by `standards/safe-delivery-standard.md`\nChoose one primary layer\n");
		[ $rc, , $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString('proof-authoring-skill.md: the skill still has an unresolved policy choice', $err);
	}

	public function testNotACanonRootAndBadArgumentsAreRefused(): void
	{
		self::assertSame(2, CommandRunner::run(new Command(), [ $this->root . '/nope' ])[0]);
		self::assertSame(2, CommandRunner::run(new Command(), [])[0]);
	}
}

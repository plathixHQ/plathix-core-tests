<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\ContractLint\Command;

/** The Document Contract structure on a fixture Canon: a correct one passes, every defect shows in the report. */
final class ContractLintCommandTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/plx-clint-' . bin2hex(random_bytes(4));
		foreach ([ 'standards', 'skills', 'loops', 'skeptics' ] as $d) {
			mkdir($this->root . '/' . $d, 0700, true);
		}
		$this->put('standards/s.md', $this->standard());
		$this->put('skills/k.md', $this->other());
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->root);
	}

	private function put(string $rel, string $text): void
	{
		if (! is_dir(dirname($this->root . '/' . $rel))) {
			mkdir(dirname($this->root . '/' . $rel), 0700, true);
		}
		file_put_contents($this->root . '/' . $rel, $text);
	}

	private function standard(string $status = 'active', string $owner = 'yes', string $extra = ''): string
	{
		return "# S\n\n## Document Contract\n- Type: `standard`\n- Status: `{$status}`\n- Canonical owner: `{$owner}`\n- Owns: x\n- Does not own: y\n- Executed by: z\n{$extra}\n## Body\ntext\n";
	}

	private function other(string $body = ''): string
	{
		return "# K\n\n## Document Contract\n- Type: `skill`\n- Status: `active`\n- Canonical owner: `no`\n- Process owner: p\n- Knowledge sources: k\n- May define: a\n- Must not define: b\n\n## Body\n{$body}\n";
	}

	/** @return array{0:int,1:string,2:string} */
	private function lint(string $mode = 'block'): array
	{
		return CommandRunner::run(new Command(), [ $this->root, '--mode=' . $mode ]);
	}

	public function testACorrectCanonPasses(): void
	{
		[ $rc, $out ] = $this->lint();
		self::assertSame(0, $rc);
		self::assertStringContainsString('0 structural violation(s), 0 inventory gap(s)', $out);
	}

	public function testReportModeNeverFailsButBlockDoes(): void
	{
		$this->put('skills/k.md', "# no contract\n");
		[ $rc, $out ] = $this->lint('report');
		self::assertSame(0, $rc);
		self::assertStringContainsString('INVENTORY-GAP: ' . $this->root . '/skills/k.md: no ## Document Contract section', $out);
		self::assertSame(1, $this->lint()[0]);
	}

	public function testMissingTypeOwnerAndFieldsAreViolations(): void
	{
		$this->put('skills/a.md', "## Document Contract\n- Status: `active`\n");
		$this->put('skills/b.md', "## Document Contract\n- Type: `skill`\n- Status: `active`\n- Process owner: p\n");
		[ $rc, $out ] = $this->lint();
		self::assertSame(1, $rc);
		self::assertStringContainsString("a.md: missing 'Type' field", $out);
		self::assertStringContainsString("b.md: missing 'Canonical owner' field", $out);
		self::assertStringContainsString("b.md: missing 'Knowledge sources' field (Type: skill)", $out);
		self::assertStringContainsString("b.md: missing 'Must not define' field (Type: skill)", $out);
	}

	public function testOwnerDeclarationsMustBeSingleAndConsistent(): void
	{
		$this->put('standards/both.md', $this->standard('active', 'yes', "- Canonical owner: `no`\n"));
		$this->put('standards/twice.md', $this->standard('active', 'yes', "- Canonical owner: `yes`\n"));
		$out = $this->lint()[1];
		self::assertStringContainsString("both.md: conflicting 'Canonical owner'", $out);
		self::assertStringContainsString("twice.md: 'Canonical owner' declared more than once", $out);
	}

	public function testStatusRules(): void
	{
		$this->put('standards/dep.md', $this->standard('deprecated'));
		$this->put('standards/depok.md', $this->standard('deprecated', 'yes', "- Replaced by: x\n"));
		$this->put('standards/hist.md', $this->standard('historical'));
		$this->put('standards/histok.md', $this->standard('historical') . "## History\nold\n");
		$this->put('standards/bad.md', $this->standard('weird'));
		$this->put('standards/nostatus.md', str_replace("- Status: `active`\n", '', $this->standard()));
		$out = $this->lint()[1];
		self::assertStringContainsString("dep.md: Status: deprecated without 'Replaced by'", $out);
		self::assertStringNotContainsString('depok.md', $out);
		self::assertStringContainsString("hist.md: Status: historical without '## History' section", $out);
		self::assertStringNotContainsString('histok.md', $out);
		self::assertStringContainsString("bad.md: invalid Status value 'weird'", $out);
		self::assertStringContainsString("nostatus.md: missing 'Status' field", $out);
	}

	public function testLinkTargetsAndAnchorsAreChecked(): void
	{
		$this->put('skills/t.md', "# T\n\n## Some Heading, With Punctuation!\n");
		$this->put('skills/l.md', $this->other("[ok](t.md#some-heading-with-punctuation) [h](t.md#anti-pattern) [a](t.md#nope) [b](missing.md) [c](../../audits/x.md) [d](https://e.com/x.md)\n"));
		$this->put('skills/t.md', "## Document Contract\n- Type: `skill`\n- Status: `active`\n- Canonical owner: `no`\n- Process owner: p\n- Knowledge sources: k\n- May define: a\n- Must not define: b\n\n## Some Heading, With Punctuation!\n## Anti-pattern\n");
		$out = $this->lint()[1];
		self::assertStringContainsString("l.md: broken anchor '#nope' in link to 't.md'", $out);
		self::assertStringContainsString("l.md: broken link target 'missing.md'", $out);
		self::assertStringNotContainsString('some-heading', $out);
		self::assertStringNotContainsString('anti-pattern', $out);
		self::assertStringNotContainsString('audits', $out);
		self::assertStringNotContainsString('e.com', $out);
	}

	public function testPreambleAndNestedSpecAreOutsideTheScopeAndSymlinksAreFollowed(): void
	{
		$this->put('skills/preamble.md', "no contract\n");
		$this->put('skills/spec/x.md', "no contract\n");
		mkdir($this->root . '/linked', 0700);
		file_put_contents($this->root . '/linked/y.md', "no contract\n");
		symlink($this->root . '/linked', $this->root . '/loops/dir');
		[ , $out ] = $this->lint();
		self::assertStringNotContainsString('preamble.md', $out);
		self::assertStringNotContainsString('spec/x.md', $out);
		self::assertStringContainsString('loops/dir/y.md: no ## Document Contract section', $out);
	}

	public function testRefusals(): void
	{
		self::assertSame(2, CommandRunner::run(new Command(), [ $this->root ])[0]);
		self::assertSame(2, CommandRunner::run(new Command(), [ $this->root, '--mode=x' ])[0]);
		self::assertSame(2, CommandRunner::run(new Command(), [ '--mode=block' ])[0]);
		self::assertSame(2, CommandRunner::run(new Command(), [ $this->root . '/none', '--mode=block' ])[0]);
	}
}

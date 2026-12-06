<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\NearDuplicates\Command;

/** Pairs of documents with common lines: a fixture Canon; the form is dropped only with --exclude-form. */
final class NearDuplicatesCommandTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/plx-neardup-' . bin2hex(random_bytes(4));
		foreach ([ 'standards', 'skills', 'loops' ] as $d) {
			mkdir($this->root . '/' . $d, 0700, true);
		}
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->root);
	}

	private function put(string $rel, string $text): void
	{
		file_put_contents($this->root . '/' . $rel, $text);
	}

	/**
	 * @param list<string> $extra
	 * @return array{0:int,1:string,2:string}
	 */
	private function check(array $extra): array
	{
		return CommandRunner::run(new Command(), array_merge([ $this->root ], $extra));
	}

	public function testPairWithEnoughCommonSentencesIsReportedAndSpacesAreNormalized(): void
	{
		$this->put('standards/a.md', "one\n  two   words \nthree\nonly-a\n");
		$this->put('skills/b.md', "one\ntwo words\nthree\nonly-b\n");
		[ $rc, $out ] = $this->check([ '--pairs', '3' ]);
		self::assertSame(0, $rc);
		self::assertStringContainsString('1 pair(s) with >= 3', $out);
		self::assertStringContainsString('PAIR: skills/b.md <-> standards/a.md: 3', $out);
		self::assertStringContainsString('0 pair(s) with >= 4', $this->check([ '--pairs', '4' ])[1]);
	}

	public function testFormIsCountedWithoutTheFlagAndCutWithIt(): void
	{
		$form = "## Document Contract\n- Type: `skill`\n## Title\nDo not use it when:\nrule-x\n| a |\n|---|---|\n";
		$this->put('skills/a.md', $form . "unique-a\n");
		$this->put('skills/b.md', $form . "unique-b\n");
		self::assertStringContainsString('1 pair(s) with >= 3', $this->check([ '--pairs', '3' ])[1]);
		[ , $out ] = $this->check([ '--pairs', '3', '--exclude-form' ]);
		self::assertStringContainsString('0 pair(s)', $out);
		self::assertStringContainsString('PAIR: skills/a.md <-> skills/b.md: 2', $this->check([ '--pairs', '2', '--exclude-form' ])[1]);
	}

	public function testSymlinksAndNonMarkdownAreIgnored(): void
	{
		$this->put('skills/a.md', "same\n");
		$this->put('skills/b.txt', "same\n");
		symlink($this->root . '/skills/a.md', $this->root . '/loops/l.md');
		self::assertStringContainsString('0 pair(s)', $this->check([ '--pairs', '1' ])[1]);
	}

	public function testBadArgumentsAndRoot(): void
	{
		self::assertSame(2, $this->check([])[0]);
		self::assertSame(2, $this->check([ '--pairs', 'x' ])[0]);
		self::assertSame(2, $this->check([ '--pairs', '1', '--bogus' ])[0]);
		self::assertSame(2, CommandRunner::run(new Command(), [ $this->root . '/nope', '--pairs', '1' ])[0]);
	}
}

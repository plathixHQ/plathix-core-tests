<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\CssFlatRoot\Command;
use Plathix\DevBin\Support\Process;

/** New flat multi-word CSS class: real git repository, index, and range. */
final class CssFlatRootCommandTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-cssflat-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/resources/css', 0700, true);
		file_put_contents($this->dir . '/resources/css/a.css', ".plathix-badge { color: red; }\n");
		file_put_contents($this->dir . '/view.php', "<div class=\"plathix-row-actions\"></div>\n");
		$this->git([ 'init', '-q' ]);
		$this->git([ 'add', '-A' ]);
		$this->git([ '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'base' ]);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/** @param list<string> $args */
	private function git(array $args): void
	{
		Process::run(array_merge([ 'git', '-C', $this->dir ], $args));
	}

	private function css(string $text): void
	{
		file_put_contents($this->dir . '/resources/css/a.css', ".plathix-badge { color: red; }\n" . $text);
		$this->git([ 'add', '-A' ]);
	}

	/** @return array{0:int,1:string,2:string} */
	private function check(?string $range = null): array
	{
		$args = [ $this->dir, 'resources/css/a.css' ];
		if ($range !== null) {
			$args[] = $range;
		}
		return CommandRunner::run(new Command(), $args);
	}

	public function testANewFlatMultiWordClassIsRed(): void
	{
		$this->css(".plathix-builder-title { margin: 0; }\n");
		[ $rc, , $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString('.plathix-builder-title', $err);
	}

	public function testBemElementsOneWordRootsAndModifiersPass(): void
	{
		$this->css(".plathix-builder__title { margin: 0; }\n.plathix-card { x: 1; }\n.plathix-badge--active { y: 2; }\n");
		self::assertSame(0, $this->check()[0]);
	}

	public function testAnElementOfANewMultiWordBlockIsStillAFlatBlockName(): void
	{
		$this->css(".plathix-block-name__elem { a: 1; }\n");
		[ $rc, , $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString('.plathix-block-name', $err);
	}

	public function testAMultiWordClassAlreadyInTheBaseTreeIsReused(): void
	{
		$this->css(".plathix-row-actions { display: flex; }\n");
		self::assertSame(0, $this->check()[0], 'class already occurs in view.php of the base state');
	}

	public function testAClassOnlyInTheIndexDoesNotCountAsExisting(): void
	{
		file_put_contents($this->dir . '/other.css', ".plathix-new-thing { a: 1; }\n");
		$this->css(".plathix-new-thing { b: 2; }\n");
		self::assertSame(1, $this->check()[0], 'it is not in the base state — only in the index');
	}

	public function testRangeUsesItsLeftSideAsTheBase(): void
	{
		$this->css(".plathix-fresh-root { a: 1; }\n");
		$this->git([ '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'add' ]);
		self::assertSame(0, $this->check()[0], 'index is empty');
		self::assertSame(1, $this->check('HEAD~1..HEAD')[0]);
	}

	public function testRefusals(): void
	{
		self::assertSame(2, $this->check('no-such-ref..HEAD')[0]);
		self::assertSame(2, CommandRunner::run(new Command(), [ $this->dir ])[0]);
	}
}

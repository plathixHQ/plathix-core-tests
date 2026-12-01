<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\JsTicketLeak\Command;
use Plathix\DevBin\Support\Process;

/** Метка тикета в добавленных строках прод-JS: настоящий git-репозиторий, диапазон и индекс. */
final class JsTicketLeakCommandTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-jsleak-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/resources/js/__tests__', 0700, true);
		file_put_contents($this->dir . '/resources/js/a.js', "const a = 1;\n");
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

	/** @return array{0:int,1:string,2:string} */
	private function check(?string $range = null): array
	{
		return CommandRunner::run(new Command(), $range === null ? [ $this->dir ] : [ $this->dir, $range ]);
	}

	private function issue(): string
	{
		return 'iss' . 'ue #' . '12';
	}

	private function label(): string
	{
		return 'PL' . 'X-AB-' . 'cd';
	}

	public function testALabelInsideAStringLiteralIsRed(): void
	{
		file_put_contents($this->dir . '/resources/js/a.js', "const a = 1;\nconsole.warn('" . $this->label() . " broke');\n");
		$this->git([ 'add', '-A' ]);
		[ $rc, , $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString('resources/js/a.js', $err);
		self::assertStringContainsString($this->label(), $err);
	}

	public function testIssueNumbersInsideCodeAreRedButCommentsAndTestsAreNot(): void
	{
		file_put_contents($this->dir . '/resources/js/a.js', "const a = 1;\n// " . $this->label() . " note\n/**\n * " . $this->issue() . " here\n */\n");
		file_put_contents($this->dir . '/resources/js/__tests__/a.test.js', "it('" . $this->label() . "', () => {});\n");
		$this->git([ 'add', '-A' ]);
		self::assertSame(0, $this->check()[0]);
		file_put_contents($this->dir . '/resources/js/a.js', "const a = 1;\nconst t = `see " . $this->issue() . "`;\n");
		$this->git([ 'add', '-A' ]);
		self::assertSame(1, $this->check()[0]);
	}

	public function testARangeIsReadInsteadOfTheIndex(): void
	{
		file_put_contents($this->dir . '/resources/js/a.js', "const a = 1;\nconst t = '" . $this->label() . "';\n");
		$this->git([ 'add', '-A' ]);
		$this->git([ '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'leak' ]);
		self::assertSame(0, $this->check()[0], 'индекс пуст');
		self::assertSame(1, $this->check('HEAD~1..HEAD')[0]);
	}

	public function testNonJsAndRefusals(): void
	{
		file_put_contents($this->dir . '/notes.md', $this->label() . "\n");
		$this->git([ 'add', '-A' ]);
		self::assertSame(0, $this->check()[0]);
		self::assertSame(2, $this->check('no-such-ref..HEAD')[0]);
		self::assertSame(2, CommandRunner::run(new Command(), [])[0]);
	}
}

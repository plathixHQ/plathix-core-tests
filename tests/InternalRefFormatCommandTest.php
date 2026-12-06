<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\InternalRefFormat\Command;
use Plathix\DevBin\Support\Process;

/** The format of the internal reference tag in the index: a real git repository, the working tree does not count. */
final class InternalRefFormatCommandTest extends TestCase
{
	private const TAG = '@internal' . '-ref(';

	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-irf-' . bin2hex(random_bytes(4));
		mkdir($this->dir, 0700);
		Process::run([ 'git', 'init', '-q', $this->dir ]);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	private function stage(string $name, string $text): void
	{
		@mkdir(dirname($this->dir . '/' . $name), 0700, true);
		file_put_contents($this->dir . '/' . $name, $text);
		Process::run([ 'git', '-C', $this->dir, 'add', $name ]);
	}

	/** @return array{0:int,1:string,2:string} */
	private function gate(): array
	{
		return CommandRunner::run(new Command(), [ $this->dir ]);
	}

	public function testAValidTagPasses(): void
	{
		$this->stage('a.php', "<?php\n// " . self::TAG . "ABC-1) ok\n");
		self::assertSame(0, $this->gate()[0]);
	}

	public function testEmptyUnclosedAndNestedTagsAreReportedWithFileAndLine(): void
	{
		$this->stage('a.php', "<?php\n// " . self::TAG . " )\n");
		$this->stage('dir/b.md', "x\ny\n" . self::TAG . "open\n");
		$this->stage('c.js', '// ' . self::TAG . "a(b))\n");
		[ $rc, , $err ] = $this->gate();
		self::assertSame(1, $rc);
		self::assertStringContainsString('pre-commit: a.php:2:// ' . self::TAG . ' )', $err);
		self::assertStringContainsString('pre-commit: dir/b.md:3:' . self::TAG . 'open', $err);
		self::assertStringContainsString('pre-commit: c.js:1:', $err);
		self::assertStringContainsString('PRE-COMMIT BLOCKED (internal-ref)', $err);
	}

	public function testOnlyTheIndexAndWatchedExtensionsCount(): void
	{
		$this->stage('a.php', "<?php\n// fine\n");
		file_put_contents($this->dir . '/a.php', "<?php\n// " . self::TAG . ")\n");
		$this->stage('notes.txt', self::TAG . ")\n");
		self::assertSame(0, $this->gate()[0], 'the working tree and .txt are not checked');
	}

	public function testADeletedFileIsNotRead(): void
	{
		$this->stage('a.php', "<?php\n");
		Process::run([ 'git', '-C', $this->dir, '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'i' ]);
		Process::run([ 'git', '-C', $this->dir, 'rm', '-q', 'a.php' ]);
		self::assertSame(0, $this->gate()[0]);
	}

	public function testRefusals(): void
	{
		self::assertSame(2, CommandRunner::run(new Command(), [ $this->dir . '/none' ])[0]);
		self::assertSame(2, CommandRunner::run(new Command(), [ 'a', 'b' ])[0]);
	}
}

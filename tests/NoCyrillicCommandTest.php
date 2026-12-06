<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\NoCyrillic\Command;

/**
 * Published scripts carry no Cyrillic. The samples are built from code points so that the checks repository itself contains no
 * Cyrillic in the test text.
 */
final class NoCyrillicCommandTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-nocyr-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/lib', 0700, true);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	private function cyr(): string
	{
		return mb_chr(0x41F, 'UTF-8') . mb_chr(0x440, 'UTF-8') . mb_chr(0x438, 'UTF-8') . mb_chr(0x432, 'UTF-8');
	}

	/**
	 * @param list<string> $extra
	 * @return array{0:int,1:string}
	 */
	private function check(array $extra = []): array
	{
		[ $rc, , $err ] = CommandRunner::run(new Command(), array_merge([ $this->dir ], $extra));
		return [ $rc, $err ];
	}

	public function testEnglishScriptsPass(): void
	{
		file_put_contents($this->dir . '/a.sh', "#!/bin/sh\necho hello\n");
		file_put_contents($this->dir . '/lib/b.sh', "# comment\n");
		self::assertSame([ 0, '' ], $this->check());
	}

	public function testCyrillicIsReportedWithFileAndLine(): void
	{
		file_put_contents($this->dir . '/lib/b.sh', "ok\necho {$this->cyr()}\n");
		[ $rc, $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString('Cyrillic in a shipped bin/ script: lib/b.sh', $err);
		self::assertStringContainsString("2:echo {$this->cyr()}", $err);
		self::assertStringContainsString('1 shipped bin/ script(s) carry Cyrillic', $err);
	}

	public function testANamedExceptionIsHonouredAndOthersStillCount(): void
	{
		file_put_contents($this->dir . '/lib/b.sh', $this->cyr());
		file_put_contents($this->dir . '/c.sh', $this->cyr());
		[ $rc, $err ] = $this->check([ '--exempt=lib/b.sh' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString(': c.sh', $err);
		self::assertStringNotContainsString(': lib/b.sh', $err);
		file_put_contents($this->dir . '/c.sh', 'plain');
		self::assertSame(0, $this->check([ '--exempt=lib/b.sh' ])[0]);
	}

	public function testBinaryAndNonUtf8FilesAreNotScanned(): void
	{
		file_put_contents($this->dir . '/blob.bin', "\0" . $this->cyr());
		file_put_contents($this->dir . '/latin1.txt', "caf\xe9 " . "\xff\xfe");
		self::assertSame(0, $this->check()[0]);
	}

	public function testMissingDirectoryAndBadArgumentsAreRefused(): void
	{
		$codes   = [];
		$codes[] = CommandRunner::run(new Command(), [ $this->dir . '/nope' ])[0];
		$codes[] = CommandRunner::run(new Command(), explode(',', ''))[0];
		self::assertSame([ 2, 2 ], $codes);
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Php81Lint\Command;
use Plathix\DevBin\Support\Process;

/** Parsing staged PHP on 8.1: the real php8.1, the real Git index. */
#[Group('php81-lint')]
final class Php81LintCommandTest extends TestCase
{
	private string $dir;

	private string $cwd;

	protected function setUp(): void
	{
		if (Process::run([ 'which', 'php8.1' ])['code'] !== 0) {
			self::markTestSkipped('php8.1 is not installed');
		}
		$this->cwd = (string) getcwd();
		$this->dir = sys_get_temp_dir() . '/plx-php81-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/vendor', 0700, true);
		Process::run([ 'git', '-C', $this->dir, 'init', '-q' ]);
		chdir($this->dir);
		putenv('PLX_PHP81');
	}

	protected function tearDown(): void
	{
		chdir($this->cwd);
		putenv('PLX_PHP81');
		TempTree::remove($this->dir);
	}

	private function stage(string $rel, string $text): void
	{
		file_put_contents($this->dir . '/' . $rel, $text);
		Process::run([ 'git', '-C', $this->dir, 'add', $rel ]);
	}

	/**
	 * @param list<string> $args
	 * @return array{0:int,1:string,2:string}
	 */
	private function lint(array $args = []): array
	{
		return CommandRunner::run(new Command(), $args);
	}

	public function testStagedValidFilesPass(): void
	{
		$this->stage('a.php', "<?php\nfinal class A { public function f(): int { return 1; } }\n");
		[ $rc, $out ] = $this->lint();
		self::assertSame(0, $rc);
		self::assertStringContainsString('1 file(s) parse on PHP 8.1', $out);
	}

	public function testSyntaxNewerThan81IsRed(): void
	{
		$this->stage('a.php', "<?php\nreadonly class A {}\n");
		[ $rc, , $err ] = $this->lint();
		self::assertSame(1, $rc);
		self::assertStringContainsString('php81-lint: a.php:', $err);
	}

	public function testTheIndexVersionIsChecked(): void
	{
		$this->stage('a.php', "<?php\nreadonly class A {}\n");
		file_put_contents($this->dir . '/a.php', "<?php\nclass A {}\n");
		self::assertSame(1, $this->lint()[0], 'the index is checked, not the working tree');
	}

	public function testVendorAndNonPhpAreSkippedAndExplicitFilesAreChecked(): void
	{
		$this->stage('vendor/x.php', "<?php\nreadonly class A {}\n");
		$this->stage('notes.txt', 'readonly class');
		self::assertSame(0, $this->lint()[0]);
		self::assertSame(1, $this->lint([ 'vendor/x.php' ])[0]);
	}

	public function testAFileMissingFromTheIndexAndAWrongInterpreterAreRefused(): void
	{
		self::assertSame(2, $this->lint([ 'ghost.php' ])[0]);
		putenv('PLX_PHP81=' . trim(Process::run([ 'which', 'php' ])['output']));
		$other = Process::run([ trim(Process::run([ 'which', 'php' ])['output']), '-r', 'echo PHP_MINOR_VERSION;' ])['output'];
		if ($other === '1') {
			self::markTestSkipped('the system php is 8.1');
		}
		[ $rc, , $err ] = $this->lint([ 'ghost.php' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('but 8.1 is required', $err);
	}
}

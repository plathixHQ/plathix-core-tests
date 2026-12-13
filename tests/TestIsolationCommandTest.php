<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\TestIsolation\Command;

/**
 * Test isolation gate. The real phpunit is replaced with a stub: it reads the test file and behaves according to its
 * first marker line (FAIL — fail, LEAK — leave a file in TMPDIR, otherwise clean), so the gate logic itself is tested,
 * not phpunit.
 */
final class TestIsolationCommandTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/plx-isolation-' . bin2hex(random_bytes(4));
		mkdir($this->root . '/tools', 0700, true);
		mkdir($this->root . '/tests', 0700, true);
		file_put_contents(
			$this->root . '/tools/phpunit',
			"<?php\n\$f = end(\$argv);\n\$t = file_get_contents(\$f);\n"
			. "if (str_contains(\$t, 'MARK:FAIL')) { echo 'boom ' . basename(\$f); exit(1); }\n"
			. "if (str_contains(\$t, 'MARK:LEAK')) { file_put_contents(getenv('TMPDIR') . '/junk.tmp', 'x'); }\n"
			. "if (getenv('PLATHIX_TEST_TMP_CLEANUP') !== '0') { exit(1); }\nexit(0);\n"
		);
	}

	protected function tearDown(): void
	{
		exec('rm -rf ' . escapeshellarg($this->root));
	}

	private function test(string $name, string $mark): void
	{
		file_put_contents($this->root . '/tests/' . $name, "<?php\n// {$mark}\n");
	}

	/**
	 * @param list<string> $args
	 * @return array{0:int,1:string,2:string}
	 */
	private function gate(array $args): array
	{
		$out = fopen('php://memory', 'w+');
		$err = fopen('php://memory', 'w+');
		self::assertIsResource($out);
		self::assertIsResource($err);
		$rc  = ( new Command($this->root . '/tools/phpunit') )->run($args, $out, $err);
		rewind($out);
		rewind($err);
		return [ $rc, (string) stream_get_contents($out), (string) stream_get_contents($err) ];
	}

	public function testCleanTreePasses(): void
	{
		$this->test('AlphaTest.php', 'MARK:OK');
		$this->test('BetaTest.php', 'MARK:OK');
		[ $rc, $out ] = $this->gate([ $this->root ]);
		self::assertSame(0, $rc);
		self::assertStringContainsString('OK', $out);
	}

	public function testFailingFileFailsAndStopsTheRun(): void
	{
		$this->test('AlphaTest.php', 'MARK:FAIL');
		$this->test('BetaTest.php', 'MARK:LEAK');
		[ $rc, , $err ] = $this->gate([ $this->root ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('FAILED isolated run', $err);
		self::assertStringContainsString('boom AlphaTest.php', $err);
		self::assertStringNotContainsString('BetaTest.php left residue', $err);
	}

	public function testResidueIsReportedForEveryLeakingFile(): void
	{
		$this->test('AlphaTest.php', 'MARK:LEAK');
		$this->test('BetaTest.php', 'MARK:LEAK');
		$this->test('GammaTest.php', 'MARK:OK');
		[ $rc, $out, $err ] = $this->gate([ $this->root ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('AlphaTest.php left residue in its TMPDIR: junk.tmp', $err);
		self::assertStringContainsString('BetaTest.php left residue in its TMPDIR: junk.tmp', $err);
		self::assertStringNotContainsString('GammaTest.php left residue', $err);
		self::assertSame('', $out);
	}

	public function testOwnTmpDirsAreRemovedAfterTheRun(): void
	{
		$this->test('AlphaTest.php', 'MARK:LEAK');
		$before = glob(sys_get_temp_dir() . '/plathix-isolation-tmp.*') ?: [];
		$this->gate([ $this->root ]);
		self::assertSame($before, glob(sys_get_temp_dir() . '/plathix-isolation-tmp.*') ?: []);
	}

	public function testCustomTestDirectoryIsScanned(): void
	{
		mkdir($this->root . '/fixtures', 0700);
		file_put_contents($this->root . '/fixtures/BadTest.php', "<?php\n// MARK:FAIL\n");
		$this->test('AlphaTest.php', 'MARK:OK');
		self::assertSame(0, $this->gate([ $this->root ])[0]);
		self::assertSame(1, $this->gate([ $this->root, 'fixtures' ])[0]);
	}

	public function testMissingPhpunitIsNoDep(): void
	{
		unlink($this->root . '/tools/phpunit');
		[ $rc, , $err ] = $this->gate([ $this->root ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('NO_DEP', $err);
	}

	public function testMissingTestDirectoryIsNoDep(): void
	{
		self::assertSame(2, $this->gate([ $this->root, 'nope' ])[0]);
	}

	public function testBadArgumentsAreRefused(): void
	{
		self::assertSame(2, $this->gate([])[0]);
		self::assertSame(2, $this->gate([ 'a', 'b', 'c' ])[0]);
	}
}

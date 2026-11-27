<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\PublishedBinComments\Command as PublishedBinCommentsCommand;

final class PublishedBinCommentsCommandTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-pbc-' . bin2hex(random_bytes(6));
		mkdir($this->dir . '/bin', 0777, true);
		file_put_contents($this->dir . '/pub.sh', "BIN_WHITELIST=(\n  a.sh\n  b.js\n  c.php\n  # заметка\n  data.json\n)\n");
		file_put_contents($this->dir . '/bin/data.json', '{}');
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/**
	 * @param list<string> $args
	 * @return array{0:int,1:string,2:string}
	 */
	private function execute(array $args): array
	{
		$out = fopen('php://memory', 'w+');
		$err = fopen('php://memory', 'w+');
		self::assertIsResource($out);
		self::assertIsResource($err);
		$rc = ( new PublishedBinCommentsCommand() )->run($args, $out, $err);
		rewind($out);
		rewind($err);
		return [ $rc, (string) stream_get_contents($out), (string) stream_get_contents($err) ];
	}

	private function writeClean(): void
	{
		file_put_contents($this->dir . '/bin/a.sh', "#!/usr/bin/env bash\necho \"pro in string\"\n# FileBird Pro and PL" . "X-PRO-1 are allowed\n");
		file_put_contents($this->dir . '/bin/b.js', "const s = '// pro';\n// clean\n");
		file_put_contents($this->dir . '/bin/c.php', "<?php\n// fine\n");
	}

	public function testMissingArgumentsIsUsageErrorWithCodeTwo(): void
	{
		[ $rc, , $err ] = $this->execute([ '--free-root=' . ProductTrees::free() ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('Usage:', $err);
	}

	public function testCleanCommentsGiveCodeZero(): void
	{
		$this->writeClean();
		[ $rc, $out ] = $this->execute([ '--free-root=' . ProductTrees::free(), $this->dir . '/pub.sh', $this->dir . '/bin' ]);
		self::assertSame(0, $rc);
		self::assertSame('', $out);
	}

	public function testCommentsNamingProAreReportedWithFileAndLineInEveryStyle(): void
	{
		file_put_contents($this->dir . '/bin/a.sh', "#!/usr/bin/env bash\n# used by the PRO build\nx=1 # plathix_pro_active\n# ProDataWiper\n# ПРО-версия\n");
		file_put_contents($this->dir . '/bin/b.js', "/* block\n   mentions pro here\n*/\n");
		file_put_contents($this->dir . '/bin/c.php', "<?php\n# hash says PRO\n");
		[ $rc, $out ] = $this->execute([ '--free-root=' . ProductTrees::free(), $this->dir . '/pub.sh', $this->dir . '/bin' ]);
		self::assertSame(1, $rc);
		self::assertSame(
			"a.sh:2: # used by the PRO build\na.sh:3: # plathix_pro_active\na.sh:4: # ProDataWiper\na.sh:5: # ПРО-версия\nb.js:2: mentions pro here\nc.php:2: # hash says PRO\n",
			$out
		);
	}

	public function testListedFileMissingEverywhereCannotBeCheckedHonestly(): void
	{
		$this->writeClean();
		unlink($this->dir . '/bin/b.js');
		[ $rc, , $err ] = $this->execute([ '--free-root=' . ProductTrees::free(), $this->dir . '/pub.sh', $this->dir . '/bin' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('b.js', $err);
	}

	public function testScriptWithoutWhitelistArrayIsCodeTwo(): void
	{
		file_put_contents($this->dir . '/pub.sh', "echo nothing\n");
		[ $rc, , $err ] = $this->execute([ '--free-root=' . ProductTrees::free(), $this->dir . '/pub.sh', $this->dir . '/bin' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('BIN_WHITELIST', $err);
	}

	public function testRuleOwnerMissingIsCodeTwoNotClean(): void
	{
		$this->writeClean();
		[ $rc, , $err ] = $this->execute([ '--free-root=' . $this->dir . '/no-free', $this->dir . '/pub.sh', $this->dir . '/bin' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('владельца правила', $err);
	}
}

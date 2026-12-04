<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\SuppressionJustification\Command as SuppressionJustificationCommand;
use Plathix\DevBin\SuppressionJustification\Gate;

final class SuppressionJustificationTest extends TestCase
{
	private function diff(string $addedLine): string
	{
		return "diff --git a/a.php b/a.php\n--- a/a.php\n+++ b/a.php\n@@ -0,0 +1 @@\n" . $addedLine . "\n";
	}

	public function testJustifiedSuppressionPasses(): void
	{
		$found = ( new Gate() )->check($this->diff('+echo 1; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped upstream'));
		self::assertSame([], $found['suppressions']);
	}

	public function testSuppressionWithoutReasonIsReportedWithFile(): void
	{
		$found = ( new Gate() )->check($this->diff('+echo 2; // phpcs:ignore WordPress.Security.EscapeOutput'));
		self::assertSame([ 'a.php: echo 2; // phpcs:ignore WordPress.Security.EscapeOutput' ], $found['suppressions']);
	}

	public function testEveryDirectiveOnOneLineIsJudgedAndEnableIsFree(): void
	{
		$found = ( new Gate() )->check($this->diff('+echo 3; /* phpcs:disable */ echo 4; // phpcs:enable'));
		self::assertCount(1, $found['suppressions']);
	}

	public function testLegacyDirectiveIsForbiddenUnconditionally(): void
	{
		$found = ( new Gate() )->check($this->diff('+// @codingStandardsIgnoreLine'));
		self::assertCount(1, $found['legacy']);
	}

	public function testNonPhpFilesAndContextLinesAreIgnored(): void
	{
		$diff = "diff --git a/a.js b/a.js\n--- a/a.js\n+++ b/a.js\n@@ -0,0 +1 @@\n+// phpcs:ignore\n";
		self::assertSame([ 'suppressions' => [], 'legacy' => [] ], ( new Gate() )->check($diff));
	}

	public function testCommandReadsTheStagedDiffOfARealRepository(): void
	{
		$dir = sys_get_temp_dir() . '/plx-supp-' . bin2hex(random_bytes(6));
		mkdir($dir, 0777, true);
		try {
			$git = static function (string ...$args) use ($dir): void {
				$proc = proc_open(array_merge([ 'git', '-C', $dir, '-c', 'user.name=t', '-c', 'user.email=t@t' ], array_values($args)), [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes);
				self::assertIsResource($proc);
				stream_get_contents($pipes[1]);
				stream_get_contents($pipes[2]);
				self::assertSame(0, proc_close($proc));
			};
			$git('init', '-q');
			file_put_contents($dir . '/a.php', "<?php\n// phpcs:ignore Foo.Bar\n");
			$git('add', 'a.php');
			[ $rc, , $err ] = CommandRunner::run(new SuppressionJustificationCommand(), [ $dir ]);
			self::assertSame(1, $rc);
			self::assertStringContainsString('a.php: // phpcs:ignore Foo.Bar', $err);
		} finally {
			TempTree::remove($dir);
		}
	}

	public function testNotAGitRepositoryCannotBeCheckedHonestly(): void
	{
		$dir = sys_get_temp_dir() . '/plx-nogit-' . bin2hex(random_bytes(6));
		mkdir($dir, 0777, true);
		[ $rc, , $err ] = CommandRunner::run(new SuppressionJustificationCommand(), [ $dir ]);
		TempTree::remove($dir);
		self::assertSame(2, $rc);
		self::assertStringContainsString('check-suppression-justification: git diff failed', $err);
	}
}

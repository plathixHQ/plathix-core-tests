<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\SafeHtmlEcho\Command as SafeHtmlEchoCommand;

final class SafeHtmlEchoCommandTest extends TestCase
{
	private PluginTree $tree;

	protected function setUp(): void
	{
		$this->tree = new PluginTree();
	}

	protected function tearDown(): void
	{
		$this->tree->remove();
	}

	public function testCleanTreeAndTestsDirectoryAreIgnored(): void
	{
		$this->tree->put('src/Ok.php', "<?php\nfunction a(): SafeHtml {\n  return wp_kses( \$z );\n}\n");
		$this->tree->put('tests/T.php', "<?php echo wp_kses(\$q);\n");
		$this->tree->track();
		[ $rc, , $err ] = CommandRunner::run(new SafeHtmlEchoCommand(), [ $this->tree->root ]);
		self::assertSame(0, $rc, $err);
	}

	public function testMultiLineDirectEchoIsReported(): void
	{
		$this->tree->put('src/V.php', "<?php\necho wp_kses(\n  \$x, [] );\n");
		$this->tree->track();
		[ $rc, , $err ] = CommandRunner::run(new SafeHtmlEchoCommand(), [ $this->tree->root ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('src/V.php:2:echo wp_kses(', $err);
	}

	public function testStringTypedFunctionReturningKsesResultIsReported(): void
	{
		$this->tree->put('src/R.php', "<?php\nfunction a(): string {\n  \$y = 1;\n  return wp_kses_post( \$y );\n}\n");
		$this->tree->track();
		[ $rc, , $err ] = CommandRunner::run(new SafeHtmlEchoCommand(), [ $this->tree->root ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString("typed ': string'", $err);
		self::assertStringContainsString('src/R.php:4:', $err);
	}

	/** An installation next to the sources (here tools/dev/vendor) is not the repository's — not scanned. */
	public function testAnUntrackedInstallationIsNotScanned(): void
	{
		$this->tree->put('src/Ok.php', "<?php\n");
		$this->tree->track();
		$this->tree->put('tools/dev/vendor/johnpbloch/wordpress-core/x.php', "<?php\necho wp_kses_post( \$b );\n");
		[ $rc, , $err ] = CommandRunner::run(new SafeHtmlEchoCommand(), [ $this->tree->root ]);
		self::assertSame(0, $rc, $err);
	}

	public function testATreeThatIsNotARepositoryCannotBeCheckedHonestly(): void
	{
		$this->tree->put('src/V.php', "<?php\necho wp_kses( \$x );\n");
		[ $rc, , $err ] = CommandRunner::run(new SafeHtmlEchoCommand(), [ $this->tree->root ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('not a git repository', $err);
	}

	public function testNotADirectoryCannotBeCheckedHonestly(): void
	{
		[ $rc, , $err ] = CommandRunner::run(new SafeHtmlEchoCommand(), [ $this->tree->root . '/missing' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('not a directory', $err);
	}

	public function testWrongArgumentCountIsUsageError(): void
	{
		[ $rc ] = CommandRunner::run(new SafeHtmlEchoCommand(), []);
		self::assertSame(2, $rc);
	}
}

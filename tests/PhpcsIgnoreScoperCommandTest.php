<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\PhpcsIgnoreScoper\Command;
use Plathix\DevBin\Support\Process;

/**
 * PHPCS suppressions must survive the php-scoper reprint. The repository and stripper are real; php-scoper is fake,
 * in three variants: preserves code, loses suppressions, shifts a suppression to another line.
 */
final class PhpcsIgnoreScoperCommandTest extends TestCase
{
	private PluginTree $tree;

	protected function setUp(): void
	{
		$this->tree = new PluginTree('plathix');
		$this->tree->put('scoper.inc.php', '<?php return [];');
		$this->tree->put('src/A.php', "<?php\nnamespace Plathix;\n// phpcs:ignore Foo.Bar\n\$a = new Foo();\n\$b = bar();\n");
		mkdir($this->tree->root . '/vendor/enshrined', 0700, true);
		file_put_contents($this->tree->root . '/vendor/enshrined/x.php', '<?php');
		Process::run([ 'git', '-C', $this->tree->root, 'init', '-q' ]);
		Process::run([ 'git', '-C', $this->tree->root, 'add', 'src', 'scoper.inc.php', 'plathix.php' ]);
		Process::run([ 'git', '-C', $this->tree->root, '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'init' ]);
	}

	protected function tearDown(): void
	{
		$this->tree->remove();
	}

	private function scoper(string $edit): void
	{
		$dir = $this->tree->root . '/tools/vendor/bin';
		@mkdir($dir, 0700, true);
		file_put_contents($dir . '/php-scoper', "#!/bin/sh\nfor a in \"\$@\"; do case \"\$a\" in --working-dir=*) in=\"\${a#--working-dir=}\";; --output-dir=*) out=\"\${a#--output-dir=}\";; --config=*) cfg=\"\${a#--config=}\";; esac; done\n(cd \"\$in\" && test -f \"\$cfg\") || { echo 'Could not find the configuration file' >&2; exit 1; }\nmkdir -p \"\$out\" && cp -a \"\$in/src\" \"\$out/src\" && cd \"\$out/src\" && {$edit}\n");
		chmod($dir . '/php-scoper', 0755);
	}

	/**
	 * @param list<string> $args
	 * @return array{0:int,1:string,2:string}
	 */
	private function gate(array $args): array
	{
		return CommandRunner::run(new Command(), array_merge([ $this->tree->root ], $args));
	}

	public function testFastFindsOnlyTrailingSuppressionsOnCodeLines(): void
	{
		$this->tree->put('src/B.php', "<?php // phpcs:ignore Foo.Bar\n\$ok = 1;\n// phpcs:ignore Foo.Baz\n\$fine = 2;\n\$bad = 3; // phpcs:ignore Foo.Qux\n");
		[ $rc, , $err ] = $this->gate([ '--fast' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('B.php:5: $bad = 3; // phpcs:ignore Foo.Qux', $err);
		self::assertStringNotContainsString('B.php:1:', $err);
		self::assertStringNotContainsString('B.php:3:', $err);
	}

	public function testFastOnAGivenFileListAndAClearTree(): void
	{
		[ $rc, $out ] = $this->gate([ '--fast' ]);
		self::assertSame(0, $rc);
		self::assertStringContainsString('OK (--fast)', $out);
		$this->tree->put('src/C.php', "<?php\n\$x = 1; // phpcs:ignore A.B\n");
		self::assertSame(0, $this->gate([ '--fast', $this->tree->root . '/src/A.php' ])[0], 'only named files are checked');
		self::assertSame(1, $this->gate([ '--fast', $this->tree->root . '/src/C.php' ])[0]);
	}

	public function testWithoutScoperConfigTheGateIsNotApplicable(): void
	{
		unlink($this->tree->root . '/scoper.inc.php');
		[ $rc, $out ] = $this->gate([ '--fast' ]);
		self::assertSame(0, $rc);
		self::assertStringContainsString('SKIPPED (phpcs-ignore-scoper-safety)', $out);
	}

	public function testFullPassesWhenTheReprintKeepsEveryAnchor(): void
	{
		$this->scoper("sed -i 's/new Foo()/new \\\\\\\\Prefix\\\\\\\\Foo()/' A.php");
		[ $rc, $out, $err ] = $this->gate([ '--full' ]);
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('OK (--full)', $out);
	}

	public function testFullWorksWithARelativeRootLikeTheOneCiPasses(): void
	{
		$this->scoper("sed -i 's/new Foo()/new \\\\\\\\Prefix\\\\\\\\Foo()/' A.php");
		$cwd = (string) getcwd();
		chdir($this->tree->root);
		try {
			[ $rc, $out, $err ] = CommandRunner::run(new Command(), [ '.', '--full' ]);
		} finally {
			chdir($cwd);
		}
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('OK (--full)', $out);
	}

	public function testFullFindsALostSuppression(): void
	{
		$this->scoper("sed -i '/phpcs:ignore/d' A.php");
		[ $rc, , $err ] = $this->gate([ '--full' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('src/A.php: was 1, became 0 (lost 1)', $err);
	}

	public function testFullFindsASuppressionThatMovedToOtherCode(): void
	{
		$this->scoper("sed -i '/phpcs:ignore/d' A.php && sed -i 's/^\\\$b = bar();/\\/\\/ phpcs:ignore Foo.Bar\\n\\\$b = bar();/' A.php");
		[ $rc, , $err ] = $this->gate([ '--full' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('phpcs:ignore is tied to different code after reprint', $err);
	}

	public function testFullWithoutScoperBinaryCannotBeChecked(): void
	{
		[ $rc, , $err ] = $this->gate([ '--full' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('comparing src requires tools/vendor/bin/php-scoper', $err);
	}

	public function testBadArgumentsAreRefused(): void
	{
		self::assertSame(2, CommandRunner::run(new Command(), explode(',', 'only-one'))[0]);
		self::assertSame(2, $this->gate([ '--other' ])[0]);
	}
}

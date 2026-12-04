<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Stripping comments from the distribution: a `core-bin` wrapper around the PHP program. Behavior is checked on ready-made
 * samples of each file type, preservation of permissions, and leaving vendor and unknown files untouched.
 */
final class StripCommentsTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-strip-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/vendor/x', 0700, true);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	private const PHP_SAMPLE = "<?php\n// plain line comment\n/**\n * Docblock about the thing.\n *\n * @param int \$a\n */\nfunction f(int \$a): int { // trailing note\n\t# hash comment\n\t/* block */\n\treturn \$a; // phpcs:ignore Foo.Bar -- reason\n}\n";

	/** @return array{0:int,1:string,2:string} */
	private function strip(string ...$extra): array
	{
		return CoreBin::run('strip-comments', array_values(array_merge([ $this->dir ], $extra)));
	}

	public function testPhpCommentsAreRemovedAndServiceFormsStay(): void
	{
		file_put_contents($this->dir . '/a.php', self::PHP_SAMPLE);
		[ $rc, , $err ] = $this->strip();
		self::assertSame(0, $rc, $err);
		self::assertSame("<?php\nfunction f(int \$a): int {\n\treturn \$a; // phpcs:ignore Foo.Bar\n}\n", file_get_contents($this->dir . '/a.php'));
	}

	/**
	 * WP-CLI reads the subcommand name from the docblock (`@subcommand`) at runtime: the docblock of a registered command method
	 * remains, while docblocks in the rest of the code are removed. Subcommands are checked on the actual ZIP by `verify-wp-cli-commands`.
	 */
	public function testWpCliCommandDocblockStaysAndOtherDocblocksGo(): void
	{
		$doc = "\t/**\n\t * Creates a folder.\n\t *\n\t * @subcommand make-it\n\t */\n";
		file_put_contents($this->dir . '/Module.php', "<?php\nWP_CLI::add_command( 'demo folder', new FolderCommand() );\n");
		file_put_contents($this->dir . '/FolderCommand.php', "<?php\nclass FolderCommand {\n" . $doc . "\tpublic function create() {}\n}\n");
		file_put_contents($this->dir . '/Other.php', "<?php\nclass Other {\n" . $doc . "\tpublic function create() {}\n}\n");
		[ $rc, , $err ] = $this->strip();
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('@subcommand make-it', (string) file_get_contents($this->dir . '/FolderCommand.php'));
		self::assertSame("<?php\nclass Other {\n\tpublic function create() {}\n}\n", file_get_contents($this->dir . '/Other.php'));
	}

	public function testCssAndShellCommentsAreRemovedAndShebangAndModeStay(): void
	{
		file_put_contents($this->dir . '/s.css', "a { /* x */ color: red; } /* tail */\n");
		file_put_contents($this->dir . '/r.sh', "#!/bin/sh\n# note\necho hi # trailing\n");
		chmod($this->dir . '/r.sh', 0755);
		self::assertSame(0, $this->strip()[0]);
		self::assertSame("a { color: red; }\n", file_get_contents($this->dir . '/s.css'));
		self::assertSame("#!/bin/sh\necho hi\n", file_get_contents($this->dir . '/r.sh'));
		self::assertSame(0755, fileperms($this->dir . '/r.sh') & 0777);
	}

	public function testVendorNodeModulesAndUnknownKindsAreNotTouched(): void
	{
		file_put_contents($this->dir . '/vendor/x/v.php', self::PHP_SAMPLE);
		mkdir($this->dir . '/node_modules/p', 0700, true);
		file_put_contents($this->dir . '/node_modules/p/i.php', self::PHP_SAMPLE);
		file_put_contents($this->dir . '/n.txt', "keep // this\n");
		file_put_contents($this->dir . '/a.php', self::PHP_SAMPLE);
		$this->strip();
		self::assertSame(self::PHP_SAMPLE, file_get_contents($this->dir . '/vendor/x/v.php'));
		self::assertSame(self::PHP_SAMPLE, file_get_contents($this->dir . '/node_modules/p/i.php'));
		self::assertSame("keep // this\n", file_get_contents($this->dir . '/n.txt'));
		self::assertNotSame(self::PHP_SAMPLE, file_get_contents($this->dir . '/a.php'));
	}

	public function testJsNeedsTheLexerAndSaysSoInsteadOfSkipping(): void
	{
		file_put_contents($this->dir . '/a.js', "// note\nconst a = 1;\n");
		[ $rc, , $err ] = $this->strip('--autoload=' . $this->dir . '/no/autoload.php');
		self::assertSame(1, $rc);
		self::assertStringContainsString('BUILD BLOCKED: comment strip: the JS lexer (Peast) is not installed', $err);
		self::assertSame("// note\nconst a = 1;\n", file_get_contents($this->dir . '/a.js'), 'file left untouched on failure');
	}

	public function testJsIsStrippedWhenTheLexerIsAvailable(): void
	{
		$autoload = (string) getenv('PEAST_AUTOLOAD');
		if ($autoload === '' || ! is_file($autoload)) {
			$autoload = dirname(__DIR__, 2) . '/Free/vendor/autoload.php';
		}
		if (! is_file($autoload)) {
			self::markTestSkipped('JS lexer (Peast) is unavailable: set PEAST_AUTOLOAD');
		}
		file_put_contents($this->dir . '/a.js', "// note\nconst a = 1; // trailing\n/* block */\n");
		self::assertSame(0, $this->strip('--autoload=' . $autoload)[0]);
		self::assertSame("const a = 1;\n", file_get_contents($this->dir . '/a.js'));
	}

	public function testStringModeReadsStdinAndKindComesFromThePath(): void
	{
		$proc = proc_open(
			[ CoreBin::node(), \Plathix\DevBin\Support\CoreBin::script('strip-comments'), '--string', 'x/style.css' ],
			[ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ],
			$pipes
		);
		self::assertIsResource($proc);
		fwrite($pipes[0], "a { /* x */ color: red; }\n");
		fclose($pipes[0]);
		$out = (string) stream_get_contents($pipes[1]);
		self::assertSame(0, proc_close($proc));
		self::assertSame("a { color: red; }\n", $out);
	}

	public function testBadArgumentsAreRefused(): void
	{
		self::assertSame(2, CoreBin::run('strip-comments', [])[0]);
		self::assertSame(2, CoreBin::run('strip-comments', [ 'a', 'b' ])[0]);
	}
}

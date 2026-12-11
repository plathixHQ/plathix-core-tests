<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\TokenEquivalence\Command;

/**
 * Stripping comments does not change code tokens. The check also proves its sensitivity: replacing the stripper with
 * code that spoils the result produces a red result. The corpus consists of sample files with all kinds of comments, HTML, and CSS.
 */
final class TokenEquivalenceCommandTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/plx-tokeq-fixture-' . bin2hex(random_bytes(4));
		mkdir($this->root . '/src/Sub', 0700, true);
		mkdir($this->root . '/resources/css', 0700, true);
		file_put_contents($this->root . '/src/A.php', "<?php\n// line comment\n/**\n * Docblock.\n */\nfunction plx_a() { # hash\n\treturn esc_html_e( 'x' ); /* tail */\n}\n");
		file_put_contents($this->root . '/src/Sub/View.php', "<?php // head ?>\n<div><!-- html comment --><p>text</p></div>\n<?php echo 1; // after\n");
		file_put_contents($this->root . '/resources/css/s.css', "/* top */\na { color: red; /* c */ background: url(data:image/png;base64,AAA/*not a comment*/); }\n.b::after { content: \"/* kept */\"; }\n");
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->root);
	}

	/** @return array{0:int,1:string,2:string} */
	private function check(?callable $stripper = null): array
	{
		return CommandRunner::run(new Command($stripper), [ $this->root ]);
	}

	public function testRealStripperKeepsTheTokensOfPhpHtmlAndCss(): void
	{
		[ $rc, $out, $err ] = $this->check();
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('token equivalence holds (checked 2 PHP files, 1 CSS files', $out);
	}

	public function testAStripperThatSpoilsCodeIsCaught(): void
	{
		$spoil = static function (string $dir): int {
			foreach (glob($dir . '/*.php') ?: [] as $file) {
				file_put_contents($file, str_replace('esc_html_e', 'XXSABOTAGEDXX', (string) file_get_contents($file)));
			}
			return 0;
		};
		[ $rc, , $err ] = $this->check($spoil);
		self::assertSame(1, $rc);
		self::assertStringContainsString('FAIL: token stream changed by comment strip: src/A.php', $err);
		self::assertStringContainsString('XXSABOTAGEDXX', $err);
		self::assertStringContainsString('RED: token equivalence violated (checked 2 PHP files, 1 CSS files)', $err);
	}

	public function testAStripperThatSpoilsCssIsCaught(): void
	{
		$spoil = static function (string $dir): int {
			foreach (glob($dir . '/*.css') ?: [] as $file) {
				file_put_contents($file, str_replace('color: red', 'color: blue', (string) file_get_contents($file)));
			}
			return 0;
		};
		[ $rc, , $err ] = $this->check($spoil);
		self::assertSame(1, $rc);
		self::assertStringContainsString('FAIL: CSS content changed by comment strip: resources/css/s.css', $err);
	}

	public function testHtmlCommentsAreIgnoredButHtmlContentIsCompared(): void
	{
		$spoil = static function (string $dir): int {
			$file = $dir . '/Sub/View.php';
			if (is_file($file)) {
				file_put_contents($file, str_replace('<p>text</p>', '<p>other</p>', (string) file_get_contents($file)));
			}
			return 0;
		};
		[ $rc, , $err ] = $this->check($spoil);
		self::assertSame(1, $rc);
		self::assertStringContainsString('src/Sub/View.php', $err);
	}

	public function testAStripperThatFailsOrAMissingTreeCannotBeJudged(): void
	{
		self::assertSame(2, $this->check(static fn (): int => 3)[0]);
		TempTree::remove($this->root . '/src');
		mkdir($this->root . '/src');
		self::assertSame(2, $this->check()[0]);
		self::assertSame(2, CommandRunner::run(new Command(), [ $this->root . '/nope' ])[0]);
	}

	public function testTheProductsOwnInstalledCoreBinIsUsedBeforeTheDeveloperSibling(): void
	{
		$pkg = $this->root . '/node_modules/plathix-core-bin';
		mkdir($pkg . '/bin', 0700, true);
		$map = [ 'name' => 'plathix-core-bin', 'bin' => [ 'strip-comments' => 'bin/strip-comments.js' ] ];
		file_put_contents($pkg . '/package.json', (string) json_encode($map));
		file_put_contents($pkg . '/' . $map['bin']['strip-comments'], "process.stderr.write('product copy');\nprocess.exit(7);\n");
		$saved = getenv('CORE_BIN');
		putenv('CORE_BIN');
		try {
			[ $rc, , $err ] = $this->check();
		} finally {
			putenv($saved === false ? 'CORE_BIN' : 'CORE_BIN=' . $saved);
		}
		self::assertSame(2, $rc, $err);
		self::assertStringContainsString('verify-token-equivalence: comment stripper failed for', $err);
	}
}

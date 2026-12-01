<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\ZipForbidden\Command;

/**
 * Исполнитель запретных шаблонов: файл правил даёт владелец (в тестах — вымышленные слова), исполнитель ничего не
 * знает о продуктах.
 */
final class ZipForbiddenCommandTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-forbid-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/art/src', 0700, true);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/** @param list<array<string,mixed>> $rules */
	private function rules(array $rules): string
	{
		$file = $this->dir . '/rules.json';
		file_put_contents($file, (string) json_encode([ 'rules' => $rules ]));
		return $file;
	}

	/** @param array<string,string> $files */
	private function tree(array $files): void
	{
		foreach ($files as $rel => $text) {
			@mkdir(dirname($this->dir . '/art/' . $rel), 0700, true);
			file_put_contents($this->dir . '/art/' . $rel, $text);
		}
	}

	/**
	 * @param list<string> $extra
	 * @return array{0:int,1:string}
	 */
	private function check(string $rules, array $extra = []): array
	{
		[ $rc, , $err ] = CommandRunner::run(new Command(), array_merge([ $this->dir . '/art', $rules ], $extra));
		return [ $rc, $err ];
	}

	public function testCleanArtifactPasses(): void
	{
		$this->tree([ 'src/a.php' => "<?php\n\$x = 1;\n" ]);
		self::assertSame([ 0, '' ], $this->check($this->rules([ [ 'id' => 'r1', 'pattern' => 'Zebrafish', 'hint' => 'no zebrafish' ] ])));
	}

	public function testAMatchIsReportedWithRuleFileLineAndHint(): void
	{
		$this->tree([ 'src/a.php' => "<?php\n\$a = 1;\n\$b = new Zebrafish();\n" ]);
		[ $rc, $err ] = $this->check($this->rules([ [ 'id' => 'animals', 'pattern' => 'Zebrafish', 'hint' => 'the zebrafish belongs elsewhere' ] ]));
		self::assertSame(1, $rc);
		self::assertSame("[animals] src/a.php:3: the zebrafish belongs elsewhere\n", $err);
	}

	public function testCodeModeIgnoresCommentLinesButAllModeDoesNot(): void
	{
		$this->tree([ 'src/a.php' => "<?php\n// mentions Zebrafish in a comment\n * docblock Zebrafish\n\$ok = 1;\n" ]);
		self::assertSame(0, $this->check($this->rules([ [ 'pattern' => 'Zebrafish', 'mode' => 'code' ] ]))[0]);
		self::assertSame(1, $this->check($this->rules([ [ 'pattern' => 'Zebrafish', 'mode' => 'all' ] ]))[0]);
		$this->tree([ 'src/b.php' => "<?php\n\$z = 'Zebrafish';\n" ]);
		self::assertSame(1, $this->check($this->rules([ [ 'pattern' => 'Zebrafish', 'mode' => 'code' ] ]))[0], 'в строке кода — находка');
	}

	public function testDefaultSkipsCoverTranslationsAndMinifiedAndCustomOnesReplaceThem(): void
	{
		$this->tree([ 'languages/x.mo' => 'Zebrafish', 'assets/app.min.js' => 'Zebrafish', 'src/vendor-like/v.php' => 'Zebrafish' ]);
		[ $rc, $err ] = $this->check($this->rules([ [ 'pattern' => 'Zebrafish' ] ]));
		self::assertSame(1, $rc);
		self::assertStringContainsString('src/vendor-like/v.php', $err);
		self::assertStringNotContainsString('x.mo', $err);
		self::assertStringNotContainsString('app.min.js', $err);
		self::assertSame(0, $this->check($this->rules([ [ 'pattern' => 'Zebrafish', 'skip_paths' => [ '**/vendor-like/**', '*.mo', '*.min.js' ] ] ]))[0]);
	}

	public function testNamedFileExceptionsAndTestOnlySkips(): void
	{
		$this->tree([ 'src/Known.php' => 'Zebrafish', 'BUILD_INFO' => "branch=Zebrafish\n" ]);
		$rule = [ 'pattern' => 'Zebrafish', 'exclude_files' => [ '**/Known.php' ], 'skip_in_test' => [ 'BUILD_INFO' ] ];
		self::assertSame(0, $this->check($this->rules([ $rule ]))[0], 'test: BUILD_INFO пропущен, Known.php исключён');
		[ $rc, $err ] = $this->check($this->rules([ $rule ]), [ '--kind=release' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('BUILD_INFO:1', $err);
		self::assertStringNotContainsString('Known.php', $err);
	}

	public function testZipArtifactIsReadWithoutItsTopDirectory(): void
	{
		$zipPath = $this->dir . '/a.zip';
		$zip     = new \ZipArchive();
		$zip->open($zipPath, \ZipArchive::CREATE);
		$zip->addFromString('plugin/src/a.php', "<?php\n\$z = 'Zebrafish';\n");
		$zip->addFromString('plugin/languages/l.mo', 'Zebrafish');
		$zip->close();
		[ $rc, , $err ] = CommandRunner::run(new Command(), [ $zipPath, $this->rules([ [ 'id' => 'z', 'pattern' => 'Zebrafish' ] ]) ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('[z] src/a.php:2:', $err);
	}

	public function testEmptyRulesBadRegexUnknownModeAndMissingArtifactCannotBeJudged(): void
	{
		$codes   = [];
		$codes[] = $this->check($this->rules([]))[0];
		$codes[] = $this->check($this->rules([ [ 'pattern' => '(' ] ]))[0];
		$codes[] = $this->check($this->rules([ [ 'pattern' => 'x', 'mode' => 'weird' ] ]))[0];
		$codes[] = CommandRunner::run(new Command(), [ $this->dir . '/nope', $this->rules([ [ 'pattern' => 'x' ] ]) ])[0];
		$codes[] = CommandRunner::run(new Command(), explode(',', 'only-one'))[0];
		self::assertSame([ 2, 2, 2, 2, 2 ], $codes);
	}

	public function testOnlyPathsLimitsARuleToMatchingFiles(): void
	{
		$this->tree([ 'assets/a.js' => '<!-- x', 'src/a.php' => '<!-- x', 'views/t.html' => '<!-- x' ]);
		[ $rc, $err ] = $this->check($this->rules([ [ 'id' => 'js-html-comment', 'pattern' => '<!--', 'only_paths' => [ '*.js' ] ] ]));
		self::assertSame(1, $rc);
		self::assertStringContainsString('assets/a.js:1', $err);
		self::assertStringNotContainsString('src/a.php', $err);
		self::assertStringNotContainsString('t.html', $err);
	}

	public function testSkipLinePatternIgnoresOnlyTheMarkedLines(): void
	{
		$this->tree([ 'src/a.php' => "<?php\n\$a = 'TOKEN-OLD'; # sweep:keep\n\$b = 'TOKEN-NEW';\n" ]);
		[ $rc, $err ] = $this->check($this->rules([ [ 'id' => 'marker', 'pattern' => 'TOKEN-[A-Z]+', 'skip_line_pattern' => '#\\s*sweep:keep\\s*$' ] ]));
		self::assertSame(1, $rc);
		self::assertStringContainsString('src/a.php:3', $err);
		self::assertStringNotContainsString('src/a.php:2', $err);
	}
}

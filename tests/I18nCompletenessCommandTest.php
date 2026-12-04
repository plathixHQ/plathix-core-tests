<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\I18nCompleteness\Command;

final class I18nCompletenessCommandTest extends TestCase
{
	private const HEADER = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Plural-Forms: nplurals=3; plural=(n%10==1 ? 0 : 1);\\n\"\n\n";

	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-i18n-' . bin2hex(random_bytes(4));
		mkdir($this->dir, 0700);
	}

	protected function tearDown(): void
	{
		exec('rm -rf ' . escapeshellarg($this->dir));
	}

	/**
	 * @param list<string> $args arguments before paths (mode)
	 * @return array{0:int,1:string,2:string}
	 */
	private function gate(string $po, string $baseline = '', array $args = [], string $header = self::HEADER): array
	{
		file_put_contents($this->dir . '/t.po', $header . $po);
		file_put_contents($this->dir . '/b.txt', $baseline);
		$out = fopen('php://memory', 'w+');
		$err = fopen('php://memory', 'w+');
		self::assertIsResource($out);
		self::assertIsResource($err);
		$rc = ( new Command() )->run(array_merge($args, [ $this->dir . '/t.po', $this->dir . '/b.txt' ]), $out, $err);
		rewind($out);
		rewind($err);
		return [ $rc, (string) stream_get_contents($out), (string) stream_get_contents($err) ];
	}

	public function testTranslatedCatalogIsClean(): void
	{
		self::assertSame(0, $this->gate("msgid \"Hello\"\nmsgstr \"Hello\"\n")[0]);
	}

	public function testNewUntranslatedStringIsReported(): void
	{
		[ $rc, , $err ] = $this->gate("msgid \"Hello\"\nmsgstr \"\"\n");
		self::assertSame(1, $rc);
		self::assertStringContainsString('NEW untranslated strings', $err);
		self::assertStringContainsString("\nHello\n", $err);
	}

	public function testBaselineAllowsKnownDebtAndIgnoresCommentsAndBlankLines(): void
	{
		self::assertSame(0, $this->gate("msgid \"Hello\"\nmsgstr \"\"\n", "# note\n\n  # indented\nHello\n")[0]);
	}

	public function testMissingBaselineFileMeansNoDebtAllowed(): void
	{
		file_put_contents($this->dir . '/t.po', self::HEADER . "msgid \"Hello\"\nmsgstr \"\"\n");
		$out = fopen('php://memory', 'w+');
		$err = fopen('php://memory', 'w+');
		self::assertIsResource($out);
		self::assertIsResource($err);
		self::assertSame(1, ( new Command() )->run([ $this->dir . '/t.po', $this->dir . '/absent.txt' ], $out, $err));
	}

	public function testMultilineMsgidIsJoinedForTheBaselineComparison(): void
	{
		$po = "msgid \"\"\n\"Long line one \"\n\"line two\"\nmsgstr \"\"\n";
		self::assertSame(1, $this->gate($po)[0]);
		self::assertSame(0, $this->gate($po, "Long line one line two\n")[0]);
	}

	public function testMsgidWithEmbeddedNewlineIsNotSilentlyIgnored(): void
	{
		[ $rc, , $err ] = $this->gate("msgid \"\"\n\"Line one\\n\"\n\"Line two\"\nmsgstr \"\"\n");
		self::assertSame(1, $rc);
		self::assertStringContainsString('Line one\nLine two', $err);
	}

	public function testFuzzyFilledObsoleteAndContextEntries(): void
	{
		$po  = "#, fuzzy\nmsgid \"Fuzzy filled\"\nmsgstr \"Fuzzy\"\n\n";
		$po .= "#~ msgid \"Obsolete\"\n#~ msgstr \"\"\n\n";
		$po .= "msgctxt \"menu\"\nmsgid \"With ctx\"\nmsgstr \"\"\n";
		[ $rc, , $err ] = $this->gate($po);
		self::assertSame(1, $rc);
		self::assertStringContainsString("\nWith ctx\n", $err);
		self::assertStringNotContainsString('Fuzzy filled', $err);
		self::assertStringNotContainsString('Obsolete', $err);
	}

	public function testPluralFormsCompleteness(): void
	{
		$full    = "msgid \"One\"\nmsgid_plural \"Many\"\nmsgstr[0] \"a\"\nmsgstr[1] \"b\"\nmsgstr[2] \"c\"\n";
		$middle  = "msgid \"P2\"\nmsgid_plural \"P2s\"\nmsgstr[0] \"a\"\nmsgstr[1] \"\"\nmsgstr[2] \"c\"\n";
		$first   = "msgid \"P1\"\nmsgid_plural \"P1s\"\nmsgstr[0] \"\"\nmsgstr[1] \"b\"\nmsgstr[2] \"c\"\n";
		self::assertSame(0, $this->gate($full)[0]);
		[ $rc, , $err ] = $this->gate($middle);
		self::assertSame(1, $rc);
		self::assertStringContainsString("\nP2\n", $err);
		self::assertStringContainsString("\nP1\n", $this->gate($first)[2]);
	}

	public function testPluralEntriesWithoutNpluralsHeaderAreRefused(): void
	{
		$po = "msgid \"One\"\nmsgid_plural \"Many\"\nmsgstr[0] \"a\"\n";
		[ $rc, , $err ] = $this->gate($po, '', [], "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain\\n\"\n\n");
		self::assertSame(2, $rc);
		self::assertStringContainsString('nplurals', $err);
	}

	public function testGluedTranslationsAreReported(): void
	{
		[ $rc, , $err ] = $this->gate("msgid \"Glue\"\nmsgstr \"First.Second\"\n");
		self::assertSame(1, $rc);
		self::assertStringContainsString('GLUED', $err);
		self::assertStringContainsString('msgid: Glue', $err);
		[ $rc ] = $this->gate("msgid \"Dup\"\nmsgstr \"Hello world and Hello world and test\"\n");
		self::assertSame(1, $rc);
	}

	public function testOrdinaryTranslationsAreNotGlued(): void
	{
		$po  = "msgid \"A\"\nmsgstr \"File. Extension\"\n\n";
		$po .= "msgid \"B\"\nmsgstr \"version 1.2 ready\"\n\n";
		$po .= "msgid \"C\"\nmsgstr \"for example i.e. like this\"\n";
		self::assertSame(0, $this->gate($po)[0]);
	}

	public function testStaleBaselineMode(): void
	{
		$po = "msgid \"Done\"\nmsgstr \"Done\"\n\nmsgid \"Open\"\nmsgstr \"\"\n";
		self::assertSame(0, $this->gate($po, "Open\n", [ '--report-stale-baseline' ])[0]);
		[ $rc, , $err ] = $this->gate($po, "Open\nDone\n", [ '--report-stale-baseline' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('baseline contains 1 line(s) already translated', $err);
		self::assertStringContainsString("\nDone\n", $err);
	}

	public function testListNewModePrintsAndSucceeds(): void
	{
		[ $rc, $out ] = $this->gate("msgid \"Open\"\nmsgstr \"\"\n\nmsgid \"Known\"\nmsgstr \"\"\n", "Known\n", [ '--list-new' ]);
		self::assertSame(0, $rc);
		self::assertSame("Open\n", $out);
	}

	public function testMissingPoFileAndBadArgumentsAreRefused(): void
	{
		$out = fopen('php://memory', 'w+');
		$err = fopen('php://memory', 'w+');
		self::assertIsResource($out);
		self::assertIsResource($err);
		self::assertSame(2, ( new Command() )->run([ '/no/such.po', '/no/b.txt' ], $out, $err));
		self::assertSame(2, ( new Command() )->run([ 'only-one' ], $out, $err));
		self::assertSame(2, ( new Command() )->run([ '--list-new' ], $out, $err));
	}
}

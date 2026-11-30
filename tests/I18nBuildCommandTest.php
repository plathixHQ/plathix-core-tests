<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\I18nBuild\Command;
use Plathix\DevBin\Support\Process;
use Plathix\DevBin\Support\TreeFiles;

/**
 * Генератор переводов. WP-CLI подменён исполняемой заглушкой (она отдаёт заранее заготовленные `.pot` и JSON),
 * gettext — настоящий: проверяется логика генератора и канон каталога, а не WP-CLI.
 */
final class I18nBuildCommandTest extends TestCase
{
	private string $dir;

	private string $repo;

	protected function setUp(): void
	{
		if (Process::which('msgmerge') === null || Process::which('msgattrib') === null || Process::which('msgcat') === null) {
			self::markTestSkipped('GNU gettext не установлен');
		}
		$this->dir  = sys_get_temp_dir() . '/plx-i18nb-' . bin2hex(random_bytes(4));
		$this->repo = $this->dir . '/repo';
		mkdir($this->repo . '/bin', 0700, true);
		mkdir($this->repo . '/languages', 0700);
		mkdir($this->dir . '/json', 0700);
		file_put_contents($this->repo . '/bin/build-i18n.config.json', (string) json_encode([
			'text_domain'   => 'plx',
			'locales'       => [ 'ru_RU' ],
			'source_paths'  => [ 'src', 'resources/js' ],
			'exclude_paths' => [ 'vendor' ],
			'bundle_map'    => [ 'assets/js/app.js' => [ 'resources/js/app/' ] ],
		]));
		file_put_contents($this->dir . '/wp', <<<'PHP'
#!/usr/bin/env php
<?php
$a = array_slice($argv, 1);
if ($a[0] === 'i18n' && ($a[1] ?? '') === '--help') { exit(0); }
if ($a[0] === 'help') { echo getenv('FAKE_WP_HELP') ?: "OPTIONS\n"; exit(0); }
if ($a[1] === 'make-pot') { copy(getenv('FAKE_POT'), $a[3]); exit(0); }
if ($a[1] === 'make-json') { foreach (glob(getenv('FAKE_JSON_DIR') . '/*.json') as $f) { copy($f, rtrim($a[2], '/') . '/' . basename($f)); } exit(0); }
if ($a[1] === 'make-mo') { touch(rtrim($a[2], '/') . '/made.mo'); exit(0); }
exit(1);
PHP);
		chmod($this->dir . '/wp', 0755);
		putenv('WP_CLI_BIN=' . $this->dir . '/wp');
		putenv('FAKE_POT=' . $this->dir . '/fake.pot');
		putenv('FAKE_JSON_DIR=' . $this->dir . '/json');
		putenv('FAKE_WP_HELP');
		file_put_contents($this->dir . '/fake.pot', "msgid \"\"\nmsgstr \"\"\n\"Project-Id-Version: x\\n\"\n\"POT-Creation-Date: 2026-01-01 10:00:00+00:00\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\n#: src/a.php:3\nmsgid \"Zebra\"\nmsgstr \"\"\n\n#: src/a.php:1\nmsgid \"Apple\"\nmsgstr \"\"\n");
	}

	protected function tearDown(): void
	{
		putenv('WP_CLI_BIN');
		putenv('FAKE_POT');
		putenv('FAKE_JSON_DIR');
		putenv('FAKE_WP_HELP');
		if (isset($this->dir)) {
			TreeFiles::remove($this->dir);
		}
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
		$rc = ( new Command() )->run($args, $out, $err);
		rewind($out);
		rewind($err);
		return [ $rc, (string) stream_get_contents($out), (string) stream_get_contents($err) ];
	}

	private function po(): string
	{
		return $this->repo . '/languages/plx-ru_RU.po';
	}

	private function writeCatalog(): void
	{
		self::assertSame(0, $this->gate([ $this->repo ])[0]);
	}

	public function testUpdateWritesTheCanonicalCatalogSortedWithoutLocationsAndDates(): void
	{
		[ $rc, $out ] = $this->gate([ $this->repo, '--update-catalog' ]);
		self::assertSame(0, $rc);
		self::assertStringContainsString('catalogs updated', $out);
		$po = (string) file_get_contents($this->po());
		self::assertStringNotContainsString('#: src', $po);
		self::assertStringContainsString('"POT-Creation-Date: \n"', $po);
		self::assertLessThan(strpos($po, 'msgid "Zebra"'), strpos($po, 'msgid "Apple"'));
	}

	public function testUpdateKeepsExistingTranslationsAndDropsStaleStrings(): void
	{
		$this->writeCatalog();
		$po = (string) file_get_contents($this->po());
		file_put_contents($this->po(), str_replace('msgid "Apple"' . "\n" . 'msgstr ""', 'msgid "Apple"' . "\n" . 'msgstr "Яблоко"', $po) . "\nmsgid \"Stale\"\nmsgstr \"Старое\"\n");
		$this->gate([ $this->repo ]);
		$after = (string) file_get_contents($this->po());
		self::assertStringContainsString('msgstr "Яблоко"', $after);
		self::assertStringNotContainsString('Stale', $after);
	}

	public function testCheckPassesRightAfterUpdate(): void
	{
		$this->writeCatalog();
		self::assertSame(0, $this->gate([ $this->repo, '--check' ])[0]);
	}

	public function testCheckFailsWhenCodeHasANewString(): void
	{
		$this->writeCatalog();
		file_put_contents($this->dir . '/fake.pot', (string) file_get_contents($this->dir . '/fake.pot') . "\nmsgid \"Brand new\"\nmsgstr \"\"\n");
		[ $rc, , $err ] = $this->gate([ $this->repo, '--check' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('is not what', $err);
		self::assertStringContainsString('+msgid "Brand new"', $err);
		self::assertStringContainsString('Fix: bash bin/build-i18n.sh', $err);
	}

	public function testCheckFailsOnHandEditedLayout(): void
	{
		$this->writeCatalog();
		file_put_contents($this->po(), (string) file_get_contents($this->po()) . "\n\n\n");
		self::assertSame(1, $this->gate([ $this->repo, '--check' ])[0]);
	}

	public function testCheckFailsWhenTheCatalogFileIsMissing(): void
	{
		[ $rc, , $err ] = $this->gate([ $this->repo, '--check' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('plx-ru_RU.po is missing', $err);
	}

	public function testCheckFailsWhenGitTracksABuildOutputUnderLanguages(): void
	{
		$this->writeCatalog();
		file_put_contents($this->repo . '/languages/plx-ru_RU-abc.json', '{}');
		foreach ([ [ 'init', '-q' ], [ 'add', '-A' ] ] as $git) {
			Process::run(array_merge([ 'git', '-C', $this->repo ], $git));
		}
		[ $rc, , $err ] = $this->gate([ $this->repo, '--check' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('languages/plx-ru_RU-abc.json is tracked', $err);
	}

	private function fakeJson(string $name, string $source, bool $header = true): void
	{
		$messages = [ 'Apple' => [ null, 'Яблоко' ] ];
		if ($header) {
			$messages[''] = [ 'domain' => 'messages', 'lang' => 'ru_RU' ];
		}
		file_put_contents($this->dir . '/json/' . $name, (string) json_encode([ 'source' => $source, 'domain' => 'messages', 'locale_data' => [ 'messages' => $messages ] ], JSON_UNESCAPED_UNICODE));
	}

	public function testBuildMergesBundleJsonUnderTheMd5NameAndRemovesTheParts(): void
	{
		$this->writeCatalog();
		$this->fakeJson('plx-ru_RU-p1.json', 'resources/js/app/a.js');
		$this->fakeJson('plx-ru_RU-p2.json', 'resources/js/app/b.js');
		$out = $this->dir . '/out';
		[ $rc, $stdout ] = $this->gate([ $this->repo, '--out=' . $out ]);
		self::assertSame(0, $rc);
		$target = $out . '/plx-ru_RU-' . md5('assets/js/app.js') . '.json';
		self::assertFileExists($target);
		self::assertFileDoesNotExist($out . '/plx-ru_RU-p1.json');
		self::assertFileDoesNotExist($out . '/plx-ru_RU-p2.json');
		self::assertFileExists($out . '/made.mo');
		self::assertStringContainsString('<- 2 sources, 1 strings', $stdout);
		self::assertStringContainsString('I18N_FILES', $stdout);
		$data = json_decode((string) file_get_contents($target), true);
		self::assertSame('assets/js/app.js', $data['source']);
		self::assertSame([ null, 'Яблоко' ], $data['locale_data']['messages']['Apple']);
		self::assertStringContainsString('"Apple":[null,"Яблоко"]', (string) file_get_contents($target));
	}

	public function testBuildRefusesJsonOfASourceNoBundleCovers(): void
	{
		$this->writeCatalog();
		$this->fakeJson('plx-ru_RU-p1.json', 'resources/js/other/x.js');
		[ $rc, , $err ] = $this->gate([ $this->repo, '--out=' . $this->dir . '/out' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('is not covered by bundle_map', $err);
	}

	public function testBuildRefusesABundleWithoutTheHeaderEntry(): void
	{
		$this->writeCatalog();
		$this->fakeJson('plx-ru_RU-p1.json', 'resources/js/app/a.js', false);
		[ $rc, , $err ] = $this->gate([ $this->repo, '--out=' . $this->dir . '/out' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('carries the "" header', $err);
	}

	public function testOldI18nCommandWithPurgeIsRefused(): void
	{
		putenv('FAKE_WP_HELP=--purge');
		[ $rc, , $err ] = $this->gate([ $this->repo, '--check' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('older than v2.7', $err);
	}

	public function testMissingWpCliAndBadInputAreRefused(): void
	{
		putenv('WP_CLI_BIN=/no/such/wp');
		self::assertSame(2, $this->gate([ $this->repo, '--check' ])[0]);
		putenv('WP_CLI_BIN=' . $this->dir . '/wp');
		self::assertSame(2, $this->gate([])[0]);
		self::assertSame(2, $this->gate([ $this->repo, '--bogus' ])[0]);
		self::assertSame(2, $this->gate([ $this->repo, '--out=' ])[0]);
		unlink($this->repo . '/bin/build-i18n.config.json');
		self::assertSame(2, $this->gate([ $this->repo ])[0]);
	}

	public function testConfigWithoutBuildKeysIsRefused(): void
	{
		file_put_contents($this->repo . '/bin/build-i18n.config.json', '{"text_domain":"plx","locales":["ru_RU"]}');
		self::assertSame(2, $this->gate([ $this->repo ])[0]);
	}
}

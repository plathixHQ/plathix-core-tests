<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Обратный индекс «архив → живой владелец»: фикстурные `spec/_done/`, `gh` подменён заглушкой, отдающей состояния issue
 * из переменной окружения.
 */
final class CheckArchiveOwnerIndexTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-archidx-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/stub', 0700, true);
		$this->put('one/spec/_done/P1/report.md', "Owned by source ticket #12 (live)\nOwned by ticket acme/tools#7 (live, open)\n");
		$this->put('one/spec/_done/P2/notes.md', "Owned by #12 (live)\nOwned by #13 (dead)\nOwned by #77 (lively)\n");
		$this->put('one/spec/_done/.hidden/x.md', "Owned by #99 (live)\n");
		$this->put('two/spec/_done/P3/a.md', "Owned by new ticket #5 (live)\n");
		file_put_contents($this->dir . '/stub/gh', "#!/bin/sh\n[ \"\$1\" = --version ] && exit 0\n[ \"\$GH_FAIL\" = 1 ] && { echo '{}'; exit 1; }\ncase \"\$4\" in *acme*) echo \"\$GH_ACME\";; *) echo \"\$GH_MAIN\";; esac\n");
		chmod($this->dir . '/stub/gh', 0755);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	private function put(string $rel, string $text): void
	{
		@mkdir(dirname($this->dir . '/' . $rel), 0700, true);
		file_put_contents($this->dir . '/' . $rel, $text);
	}

	/**
	 * @param list<string>         $extra
	 * @param array<string,string> $env
	 * @return array{0:int,1:string,2:string}
	 */
	private function index(array $extra, array $env = []): array
	{
		$args = array_merge([ '--repos', $this->dir . '/one,' . $this->dir . '/two', '--default-owner-repo', 'org/main' ], $extra);
		$env  = array_merge([
			'PATH'    => $this->dir . '/stub:' . (string) getenv('PATH'),
			'GH_MAIN' => '{"data":{"repository":{"i5":{"number":5,"state":"OPEN"},"i12":{"number":12,"state":"OPEN"}}}}',
			'GH_ACME' => '{"data":{"repository":{"i7":{"number":7,"state":"OPEN"}}}}',
		], $env);
		return CoreBin::run('check-archive-owner-index', $args, $env);
	}

	public function testOfflineIndexListsEveryLiveOwnerFormAndSkipsHiddenAndDead(): void
	{
		[ $rc, $out ] = $this->index([ '--no-github' ]);
		self::assertSame(0, $rc);
		self::assertStringContainsString('обратный индекс архивов: 4 ссылок, репозиториев просканировано: 2', $out);
		self::assertStringContainsString('уникальных заявленных владельцев: 3', $out);
		self::assertStringContainsString('  org/main#12  state=unknown(--no-github)  refs=2', $out);
		self::assertStringContainsString('  acme/tools#7  state=unknown(--no-github)  refs=1', $out);
		self::assertStringContainsString('  org/main#5  state=unknown(--no-github)  refs=1', $out);
		self::assertStringNotContainsString('#99', $out);
		self::assertStringNotContainsString('#13', $out);
		self::assertStringNotContainsString('#77', $out);
	}

	public function testAllOpenOwnersPass(): void
	{
		[ $rc, $out ] = $this->index([]);
		self::assertSame(0, $rc);
		self::assertStringContainsString('обратный индекс OK — все 3 заявленных владельцев открыты (4 ссылок)', $out);
	}

	public function testAClosedOwnerFailsWithEveryArchiveReference(): void
	{
		[ $rc, , $err ] = $this->index([ '--quiet' ], [ 'GH_MAIN' => '{"data":{"repository":{"i5":{"number":5,"state":"OPEN"},"i12":{"number":12,"state":"CLOSED"}}}}' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('архивные остатки под ЗАКРЫТЫМИ владельцами (2 ссылок)', $err);
		self::assertStringContainsString('org/main#12 CLOSED, архивных ссылок: 2', $err);
		self::assertStringContainsString('    one/spec/_done/P1/report.md:1', $err);
		self::assertStringContainsString('    one/spec/_done/P2/notes.md:1', $err);
		self::assertStringContainsString('ARCHIVE OWNER INDEX FAILED', $err);
	}

	public function testInputErrors(): void
	{
		self::assertSame(2, $this->index([], [ 'GH_FAIL' => '1' ])[0]);
		self::assertSame(2, $this->index([], [ 'GH_MAIN' => 'not json' ])[0]);
		self::assertSame(2, CoreBin::run('check-archive-owner-index', [ '--no-github' ])[0], '--repos обязателен');
		self::assertSame(2, CoreBin::run('check-archive-owner-index', [ '--repos', $this->dir . '/none', '--no-github' ])[0]);
		self::assertSame(2, CoreBin::run('check-archive-owner-index', [ '--repos', $this->dir . '/stub', '--no-github' ])[0], 'нет spec/_done');
		[ $rc, , $err ] = CoreBin::run('check-archive-owner-index', [ '--repos', $this->dir . '/one', '--no-github' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('без владельца', $err);
		self::assertSame(2, CoreBin::run('check-archive-owner-index', [ '--bogus' ])[0]);
	}
}

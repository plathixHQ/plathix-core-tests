<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\ScoperAutoload\Command;

/**
 * Псевдонимы функций, объявленные scoper-автозагрузкой, не должны подменять функции ядра WordPress.
 */
final class ScoperAutoloadCommandTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-scoperauto-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/vendor', 0700, true);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/** @param list<string> $names */
	private function autoload(array $names): void
	{
		$body = "<?php\n";
		foreach ($names as $name) {
			$body .= "if (!function_exists('{$name}')) { function {$name}() {} }\n";
		}
		file_put_contents($this->dir . '/vendor/scoper-autoload.php', $body);
	}

	/**
	 * @param list<string> $extra
	 * @return array{0:int,1:string}
	 */
	private function check(array $extra = []): array
	{
		[ $rc, , $err ] = CommandRunner::run(new Command(), array_merge([ $this->dir ], $extra));
		return [ $rc, $err ];
	}

	public function testOnlyTheDefaultAllowedAliasPasses(): void
	{
		$this->autoload([ 'sysexit', 'sysexit' ]);
		self::assertSame([ 0, '' ], $this->check());
	}

	public function testALeakedAliasIsNamedWithTheCure(): void
	{
		$this->autoload([ 'sysexit', 'wp_parse_url', 'esc_html' ]);
		[ $rc, $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString("  - esc_html\n  - wp_parse_url\n", $err);
		self::assertStringContainsString("exclude-functions", $err);
	}

	public function testAnExplicitAllowListReplacesTheDefault(): void
	{
		$this->autoload([ 'sysexit', 'lib_helper' ]);
		self::assertSame(0, $this->check([ '--allow=sysexit', '--allow=lib_helper' ])[0]);
		self::assertSame(1, $this->check([ '--allow=lib_helper' ])[0], 'sysexit больше не разрешён');
	}

	public function testNoAutoloadFileMeansNothingToCheck(): void
	{
		rmdir($this->dir . '/vendor');
		self::assertSame(0, $this->check()[0]);
	}

	public function testBadArgumentsAreRefused(): void
	{
		self::assertSame(2, CommandRunner::run(new Command(), [])[0]);
		self::assertSame(2, CommandRunner::run(new Command(), [ 'a', 'b' ])[0]);
	}
}

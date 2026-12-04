<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\ZipContent\Command;

/**
 * AI-tool traces and internal IPv4 addresses in the delivery package. ZIPs are real archives in a temporary directory.
 */
final class ZipContentCommandTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-zipcont-' . bin2hex(random_bytes(4));
		mkdir($this->dir, 0700);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/** @param array<string,string> $files */
	private function zip(array $files): string
	{
		$path = $this->dir . '/a.zip';
		$zip  = new \ZipArchive();
		$zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
		foreach ($files as $rel => $text) {
			$zip->addFromString('plugin/' . $rel, $text);
		}
		$zip->close();
		return $path;
	}

	/**
	 * @param array<string,string> $files
	 * @return array{0:int,1:string}
	 */
	private function check(array $files): array
	{
		[ $rc, , $err ] = CommandRunner::run(new Command(), [ $this->zip($files) ]);
		return [ $rc, $err ];
	}

	public function testCleanTextPasses(): void
	{
		self::assertSame([ 0, '' ], $this->check([ 'a.php' => "<?php\n\$host = 'localhost';\n\$v = '1.10.0.0';\n" ]));
	}

	public function testAiToolingNamesAreFoundCaseInsensitivelyWithFileAndLine(): void
	{
		[ $rc, $err ] = $this->check([ 'src/a.php' => "<?php\n// line two\n// Generated with CLAUDE help\n" ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('AI-tooling mention: plugin/src/a.php:3', $err);
		foreach ([ 'anthropic', 'ChatGPT', 'Copilot', 'codex' ] as $name) {
			self::assertSame(1, $this->check([ 'a.txt' => "x {$name} y" ])[0], $name);
		}
	}

	public function testEveryPrivateAndLoopbackRangeIsFound(): void
	{
		foreach ([ [ 10, 1, 2, 3 ], [ 127, 0, 0, 1 ], [ 192, 168, 1, 5 ], [ 172, 16, 0, 1 ], [ 172, 31, 255, 255 ] ] as $octets) {
			$ip = implode('.', $octets);
			[ $rc, $err ] = $this->check([ 'a.php' => "<?php \$h = '{$ip}';" ]);
			self::assertSame(1, $rc, $ip);
			self::assertStringContainsString("internal IP address {$ip}", $err);
		}
	}

	public function testPublicAddressesAndLookalikesAreNotFindings(): void
	{
		foreach ([ [ 172, 32, 0, 1 ], [ 8, 8, 8, 8 ], [ 10, 1, 2 ], [ 110, 1, 2, 3 ], [ 1, 10, 0, 0 ], [ 192, 169, 0, 1 ], [ 203, 0, 113, 7 ] ] as $octets) {
			$text = implode('.', $octets);
			self::assertSame(0, $this->check([ 'a.php' => "<?php \$h = '{$text}';" ])[0], $text);
		}
	}

	public function testVendorMinifiedMapsTranslationsAndBinariesAreNotScanned(): void
	{
		$files = [
			'vendor/pkg/a.php'  => 'claude ' . implode('.', [ 10, 0, 0, 1 ]),
			'assets/app.min.js' => 'codex ' . implode('.', [ 192, 168, 0, 1 ]),
			'assets/app.js.map' => 'copilot',
			'languages/x.mo'    => 'anthropic',
			'static/blob.bin'   => "claude\0binary",
		];
		self::assertSame(0, $this->check($files)[0]);
	}

	public function testStageDirectoryIsScannedToo(): void
	{
		mkdir($this->dir . '/stage/src', 0700, true);
		file_put_contents($this->dir . '/stage/src/a.php', "<?php // " . implode('.', [ 10, 9, 8, 7 ]) . "\n");
		[ $rc, , $err ] = CommandRunner::run(new Command(), [ $this->dir . '/stage' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('src/a.php:1', $err);
	}

	public function testMissingArtifactAndBadArgumentsAreRefused(): void
	{
		$codes   = [];
		$codes[] = CommandRunner::run(new Command(), [ $this->dir . '/nope.zip' ])[0];
		$codes[] = CommandRunner::run(new Command(), explode(',', 'a,b'))[0];
		self::assertSame([ 2, 2 ], $codes);
	}
}

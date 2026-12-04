<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\OrphanVendor\Command;

final class OrphanVendorCommandTest extends TestCase
{
	private string $stage;

	protected function setUp(): void
	{
		$this->stage = sys_get_temp_dir() . '/plx-orphan-' . bin2hex(random_bytes(4));
		mkdir($this->stage . '/vendor/acme/lib/src', 0700, true);
	}

	protected function tearDown(): void
	{
		exec('rm -rf ' . escapeshellarg($this->stage));
	}

	private function put(string $rel, string $text): string
	{
		$path = $this->stage . '/' . $rel;
		@mkdir(dirname($path), 0700, true);
		file_put_contents($path, $text);
		return $path;
	}

	/**
	 * @param array<string,string>       $classmap
	 * @param array<string,list<string>> $psr4
	 * @param list<string>               $filesAutoload
	 * @param list<string>               $packages
	 * @return array{0:int,1:string,2:string}
	 */
	private function gate(array $classmap, array $psr4, array $filesAutoload, array $packages = [ 'acme/lib' ]): array
	{
		$cm        = $this->put('classmap.php', '<?php return ' . var_export($classmap, true) . ';');
		$ps        = $this->put('psr4.php', '<?php return ' . var_export($psr4, true) . ';');
		$installed = $this->put('installed.json', (string) json_encode([ 'packages' => [ [ 'name' => 'acme/lib', 'autoload' => [ 'files' => $filesAutoload ] ] ] ]));
		$out       = fopen('php://memory', 'w+');
		$err       = fopen('php://memory', 'w+');
		self::assertIsResource($out);
		self::assertIsResource($err);
		$rc = ( new Command() )->run(array_merge([ $this->stage, $cm, $ps, $installed ], $packages), $out, $err);
		rewind($out);
		rewind($err);
		return [ $rc, (string) stream_get_contents($out), (string) stream_get_contents($err) ];
	}

	public function testEveryKindOfReaderCoversItsFile(): void
	{
		$mapped = $this->put('vendor/acme/lib/mapped.php', "<?php\n");
		$this->put('vendor/acme/lib/src/Thing.php', "<?php\nfinal class Thing {}\n");
		$this->put('vendor/acme/lib/helpers.php', "<?php\n");
		[ $rc, $out ] = $this->gate([ 'Mapped' => $mapped ], [ 'Acme\\' => [ $this->stage . '/vendor/acme/lib/src' ] ], [ 'helpers.php' ]);
		self::assertSame(0, $rc);
		self::assertSame('', $out);
	}

	public function testFileWithoutAnyReaderIsListed(): void
	{
		$this->put('vendor/acme/lib/stray.php', "<?php\n");
		[ $rc, $out ] = $this->gate([], [], []);
		self::assertSame(0, $rc, 'Found files do not affect the exit code (the caller decides whether to fail)');
		self::assertSame("vendor/acme/lib/stray.php\n", $out);
	}

	public function testStandaloneScriptInsidePsr4DirectoryIsListed(): void
	{
		$this->put('vendor/acme/lib/src/Thing.php', "<?php\nclass Thing {}\n");
		$this->put('vendor/acme/lib/src/scan.php', "<?php\necho 'cli';\n");
		[ , $out ] = $this->gate([], [ 'Acme\\' => [ $this->stage . '/vendor/acme/lib/src' ] ], []);
		self::assertSame("vendor/acme/lib/src/scan.php\n", $out);
	}

	public function testNonComposerPackageAndMissingPackageAreSkipped(): void
	{
		mkdir($this->stage . '/vendor/woocommerce/action-scheduler', 0700, true);
		$this->put('vendor/woocommerce/action-scheduler/loose.php', "<?php\n");
		[ $rc, $out ] = $this->gate([], [], [], [ 'woocommerce/action-scheduler', 'absent/pkg' ]);
		self::assertSame(0, $rc);
		self::assertSame('', $out);
	}

	public function testMissingInputFileIsRefused(): void
	{
		$out = fopen('php://memory', 'w+');
		$err = fopen('php://memory', 'w+');
		self::assertIsResource($out);
		self::assertIsResource($err);
		self::assertSame(2, ( new Command() )->run([ $this->stage, '/no/a', '/no/b', '/no/c' ], $out, $err));
		self::assertSame(2, ( new Command() )->run([ 'x' ], $out, $err));
	}
}

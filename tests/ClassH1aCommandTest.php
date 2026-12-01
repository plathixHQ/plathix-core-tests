<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\ClassH1a\Command as ClassH1aCommand;

final class ClassH1aCommandTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-h1a-' . bin2hex(random_bytes(6));
		mkdir($this->dir . '/pro/src/DevContracts', 0777, true);
		mkdir($this->dir . '/free/Infra', 0777, true);
		file_put_contents($this->dir . '/free/Infra/Thing.php', "<?php\nnamespace Plathix\\Infra;\nclass Thing { const CONST_OK = 1; public function present() {} }\n");
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	private function manifest(string $dependencies): void
	{
		file_put_contents($this->dir . '/pro/src/DevContracts/FreeDependencyManifest.php', "<?php\nnamespace PlathixPro\\DevContracts;\nfinal class FreeDependencyManifest { public const DEPENDENCIES = " . $dependencies . "; }\n");
	}

	public function testEverythingPresentIsClean(): void
	{
		$this->manifest("[ 'Plathix\\\\Infra\\\\Thing' => [ 'present', 'CONST_OK', '__construct', 'class' ] ]");
		[ $rc, $out ] = CommandRunner::run(new ClassH1aCommand(), [ $this->dir . '/pro', $this->dir . '/free' ]);
		self::assertSame(0, $rc);
		self::assertSame('', $out);
	}

	public function testMissingMemberAndMissingClassArePrinted(): void
	{
		$this->manifest("[ 'Plathix\\\\Infra\\\\Thing' => [ 'present', 'gone' ], 'Plathix\\\\Infra\\\\Absent' => [ 'x' ] ]");
		[ $rc, $out ] = CommandRunner::run(new ClassH1aCommand(), [ $this->dir . '/pro', $this->dir . '/free' ]);
		self::assertSame(1, $rc);
		self::assertSame("Plathix\\Infra\\Thing::gone\nPlathix\\Infra\\Absent::*\n", $out);
	}

	public function testMissingManifestIsInfrastructureCodeTwenty(): void
	{
		[ $rc, , $err ] = CommandRunner::run(new ClassH1aCommand(), [ $this->dir . '/nope', $this->dir . '/free' ]);
		self::assertSame(20, $rc);
		self::assertStringContainsString('INFRASTRUCTURE', $err);
	}

	public function testMissingArgumentsIsUsageError(): void
	{
		[ $rc ] = CommandRunner::run(new ClassH1aCommand(), [ $this->dir ]);
		self::assertSame(1, $rc);
	}
}

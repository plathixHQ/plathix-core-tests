<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\ManagedPlaceExit\Command as ManagedPlaceExitCommand;
use Plathix\DevBin\ManagedPlaceExit\Runner;

final class ManagedPlaceExitTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-mpe-' . bin2hex(random_bytes(6));
		mkdir($this->dir . '/src/Infrastructure', 0777, true);
		file_put_contents($this->dir . '/src/Infrastructure/Bad.php', "<?php\n");
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	public function testReportWithoutFindingsIsClean(): void
	{
		$result = ( new Runner() )->verdict('{"called":{"A::b":2},"findings":[]}', $this->dir);
		self::assertSame(Runner::CLEAN, $result['code']);
	}

	public function testFindingsArePrintedAndNamedClassFilesListed(): void
	{
		$report = (string) json_encode([ 'called' => [ 'x' => 1 ], 'findings' => [ 'Plathix\\Infrastructure\\Bad::leak returns path' ] ]);
		$result = ( new Runner() )->verdict($report, $this->dir);
		self::assertSame(Runner::FINDINGS, $result['code']);
		self::assertSame([ 'Plathix\\Infrastructure\\Bad::leak returns path', 'path: src/Infrastructure/Bad.php' ], $result['lines']);
	}

	public function testPerimeterThatCalledNothingIsNotClean(): void
	{
		$this->expectException(\RuntimeException::class);
		( new Runner() )->verdict('{"called":{"A::b":0},"findings":[]}', $this->dir);
	}

	public function testGarbageReportIsNotClean(): void
	{
		$this->expectException(\RuntimeException::class);
		( new Runner() )->verdict('not json', $this->dir);
	}

	public function testMissingSourceDetectorOrVendorCannotBeCheckedHonestly(): void
	{
		[ $rc, , $err ] = CommandRunner::run(new ManagedPlaceExitCommand(), [ '--free-root=' . $this->dir, $this->dir . '/nowhere' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('missing src/ directory', $err);
		[ $rc, , $err ] = CommandRunner::run(new ManagedPlaceExitCommand(), [ '--free-root=' . $this->dir, $this->dir ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('missing detector', $err);
		mkdir($this->dir . '/tests/fixtures', 0777, true);
		file_put_contents($this->dir . '/tests/fixtures/managed-perimeter.php', "<?php\n");
		[ $rc, , $err ] = CommandRunner::run(new ManagedPlaceExitCommand(), [ '--free-root=' . $this->dir, $this->dir ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('missing vendor/', $err);
	}

	public function testUsageErrorWithoutFreeRoot(): void
	{
		[ $rc ] = CommandRunner::run(new ManagedPlaceExitCommand(), [ $this->dir ]);
		self::assertSame(2, $rc);
	}
}

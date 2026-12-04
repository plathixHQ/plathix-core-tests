<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\RouteMarker\Command;

/** Three route markers in the issue body: each is counted only as a whole line. */
final class RouteMarkerCommandTest extends TestCase
{
	private function rc(string $body): int
	{
		return CommandRunner::run(new Command($body), [])[0];
	}

	public function testEachOfTheThreeMarkersPasses(): void
	{
		self::assertSame(0, $this->rc("text\nRoot-Cause-Ref: #123\nmore"));
		self::assertSame(0, $this->rc("Distinct-Root-Cause-Evidence: the log shows a different path\n"));
		self::assertSame(0, $this->rc("New-Root-Cause: true"));
	}

	public function testMissingOrMalformedMarkersAreRed(): void
	{
		self::assertSame(1, $this->rc(''));
		self::assertSame(1, $this->rc('no marker here'));
		self::assertSame(1, $this->rc('Root-Cause-Ref: 123'));
		self::assertSame(1, $this->rc('Root-Cause-Ref: #abc'));
		self::assertSame(1, $this->rc('see Root-Cause-Ref: #123 inline'));
		self::assertSame(1, $this->rc('New-Root-Cause: false'));
		self::assertSame(1, $this->rc('Distinct-Root-Cause-Evidence: '));
	}
}

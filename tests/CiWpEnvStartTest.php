<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The sole owner of wp-env startup in CI: retry only on an infrastructure failure while building images. Instead of
 * pnpm, a stub returns prearranged exit codes and output by attempt number.
 */
final class CiWpEnvStartTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-wpenv-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/stub', 0700, true);
		file_put_contents($this->dir . '/stub/pnpm', "#!/bin/sh\nn=\$(( \$(cat \"\$STATE\" 2>/dev/null || echo 0) + 1 ))\necho \$n > \"\$STATE\"\necho \"\$*\" >> \"\$STATE.args\"\nline=\$(sed -n \"\${n}p\" \"\$PLAN\")\n[ -n \"\$line\" ] || line='0|ok'\necho \"\${line#*|}\"\nexit \"\${line%%|*}\"\n");
		chmod($this->dir . '/stub/pnpm', 0755);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/**
	 * @param list<string> $plan "code|output" lines by attempt
	 * @param list<string> $args
	 * @return array{0:int,1:int,2:string} exit code, number of pnpm runs, arguments of the last run
	 */
	private function start(array $plan, array $args = [ '--config', '.wp-env.release.json' ], string $path = ''): array
	{
		@unlink($this->dir . '/state');
		@unlink($this->dir . '/state.args');
		file_put_contents($this->dir . '/plan', implode("\n", $plan) . "\n");
		[ $rc ] = CoreBin::run('ci-wp-env-start', $args, [
			'PATH'               => $path !== '' ? $path : $this->dir . '/stub:' . (string) getenv('PATH'),
			'STATE'              => $this->dir . '/state',
			'PLAN'               => $this->dir . '/plan',
			'CI_WP_ENV_PAUSE'    => '0',
		]);
		$calls = (int) @file_get_contents($this->dir . '/state');
		$last  = (string) @file_get_contents($this->dir . '/state.args');
		return [ $rc, $calls, trim($last) ];
	}

	public function testLeaseErrorIsRetriedAndSucceedsOnSecondAttempt(): void
	{
		[ $rc, $calls ] = $this->start([ '1|failed to solve: lease does not exist: not found', '0|WordPress development site started' ]);
		self::assertSame([ 0, 2 ], [ $rc, $calls ]);
	}

	public function testApkExitCodeIsRetried(): void
	{
		[ $rc, $calls ] = $this->start([ '1|apk add --no-cache git did not complete successfully: exit code 1', '0|ok' ]);
		self::assertSame([ 0, 2 ], [ $rc, $calls ]);
	}

	public function testOrdinaryFailureKeepsWpEnvCodeAndIsNotRetried(): void
	{
		[ $rc, $calls ] = $this->start([ '7|Error: The plugin directory does not exist' ]);
		self::assertSame([ 7, 1 ], [ $rc, $calls ]);
	}

	public function testInfrastructureFailureThatNeverPassesStopsAfterThreeAttempts(): void
	{
		[ $rc, $calls ] = $this->start([ '1|lease does not exist', '1|lease does not exist', '1|lease does not exist' ]);
		self::assertSame([ 1, 3 ], [ $rc, $calls ]);
	}

	public function testConfigIsPassedToWpEnv(): void
	{
		[ , , $args ] = $this->start([ '0|ok' ]);
		self::assertSame('exec wp-env --config=.wp-env.release.json start', $args);
		[ , , $plain ] = $this->start([ '0|ok' ], []);
		self::assertSame('exec wp-env start', $plain);
	}

	public function testMissingPnpmAndBadArgumentsAreRefused(): void
	{
		$node = (string) trim((string) shell_exec('command -v node'));
		mkdir($this->dir . '/nop');
		symlink($node, $this->dir . '/nop/node');
		self::assertSame(2, $this->start([ '0|ok' ], [], $this->dir . '/nop')[0]);
		self::assertSame(2, $this->start([ '0|ok' ], [ 'unexpected' ])[0]);
	}
}

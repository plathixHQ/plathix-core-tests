<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * `stand-cli-token-smoke`: the persistence matrix of service tokens on a stand. A live stand is not available in a test (ssh, secrets), so `ssh` on
 * PATH is a real executable double that, by the base64 payload of `wp eval-file` and by the `wp`/`curl` commands, keeps the token store in a file, like a
 * stand. Axes: a green Free run (CLI + REST) and PRO (CLI only); bad input (a stand that does not persist `generate` is red and names the root bug; a view
 * token that gets 403 is red); no dependency (no SSH_TARGET or no ssh binary is a refusal with a reason); teardown (E2E-SMOKE tokens are removed).
 */
final class StandCliTokenSmokeTest extends TestCase
{
	private const FAKE_SSH = <<<'PHP'
#!%s
<?php
$statePath = (string) getenv('FAKE_STAND_STATE');
$mode      = (string) getenv('FAKE_STAND_MODE');
$state     = is_file($statePath) ? json_decode((string) file_get_contents($statePath), true) : [ 'tokens' => [], 'n' => 0, 'calls' => [] ];
$command   = end($argv);
$state['calls'][] = $command;
if (str_contains($command, 'service-token generate')) {
	preg_match('/--label=(\S+)/', str_replace([ "'", '"' ], '', $command), $m);
	$state['n']++;
	if ($mode !== 'no-persist') {
		$id = 't' . $state['n'];
		$state['tokens'][$id] = [ 'label' => $m[1] ];
	} else {
		$id = 'ghost' . $state['n'];
	}
	echo 'KEY-' . $id, "\n";
} elseif (str_contains($command, 'eval-file')) {
	preg_match('/echo (\S+) \| base64 -d/', $command, $m);
	$code = (string) base64_decode($m[1]);
	if (str_contains($code, 'foreach') && str_contains($code, 'E2E-SMOKE')) {
		$state['tokens'] = array_filter($state['tokens'], static fn (array $t): bool => ! str_starts_with($t['label'], 'E2E-SMOKE'));
	} elseif (str_contains($code, 'count(')) {
		echo count($state['tokens']);
	} elseif (str_contains($code, 'record_last_used')) {
		echo 'set';
	} elseif (str_contains($code, '->delete(')) {
		echo 'gone';
	}
} elseif (str_contains($command, 'curl')) {
	$key = str_contains($command, 'X-Plathix-Key');
	echo $key ? ($mode === 'view-403' ? '403' : '200') : '401';
}
file_put_contents($statePath, json_encode($state));
PHP;

	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-smoke-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/stub', 0700, true);
		file_put_contents($this->dir . '/stub/ssh', sprintf(self::FAKE_SSH, PHP_BINARY) . "\n");
		chmod($this->dir . '/stub/ssh', 0755);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/**
	 * @param array<string,string> $extra
	 * @return array{0:int,1:string,2:string}
	 */
	private function smoke(string $edition, array $extra = [], bool $stub = true, bool $target = true): array
	{
		return CoreBin::run('stand-cli-token-smoke', [ '--edition', $edition ], array_merge([
			'PATH'             => $stub ? $this->dir . '/stub:' . (string) getenv('PATH') : $this->dir . '/empty',
			'FAKE_STAND_STATE' => $this->dir . '/state.json',
			'SSH_TARGET'       => $target ? 'user@stand.invalid' : '',
		], $extra));
	}

	/** @return array<string,mixed> */
	private function state(): array
	{
		return is_file($this->dir . '/state.json') ? (array) json_decode((string) file_get_contents($this->dir . '/state.json'), true) : [];
	}

	public function testGreenFreeRunsCliAndRestAndCleansUp(): void
	{
		[ $rc, $out, $err ] = $this->smoke('free');
		self::assertSame(0, $rc, $out . $err);
		foreach ([ 'generate -> stored=1', 'generate x2 -> stored=2', 'delete -> token gone', 'record_last_used -> timestamp set', 'REST without a token -> 401', 'REST view token -> 200' ] as $line) {
			self::assertStringContainsString($line, $out);
		}
		$left = array_filter((array) ($this->state()['tokens'] ?? []), static fn (array $t): bool => str_starts_with($t['label'], 'E2E-SMOKE'));
		self::assertSame([], $left, 'E2E-SMOKE tokens were not removed');
	}

	public function testGreenProRunsCliOnly(): void
	{
		[ $rc, $out, $err ] = $this->smoke('pro');
		self::assertSame(0, $rc, $out . $err);
		self::assertStringContainsString('generate x2 -> stored=2', $out);
		self::assertStringNotContainsString('REST', $out);
		$calls = implode(' ', (array) ($this->state()['calls'] ?? []));
		self::assertSame(1, preg_match('/echo (\S+) \| base64 -d/', $calls, $m), $calls);
		self::assertStringContainsString('PlathixPro', (string) base64_decode($m[1] ?? ''));
	}

	public function testAStandThatDoesNotPersistFailsAndNamesTheRootBug(): void
	{
		[ $rc, , $err ] = $this->smoke('free', [ 'FAKE_STAND_MODE' => 'no-persist' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('create did not persist — root bug', $err);
	}

	public function testAForbiddenViewTokenFails(): void
	{
		[ $rc, , $err ] = $this->smoke('free', [ 'FAKE_STAND_MODE' => 'view-403' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('view token GET media-grid -> 403', $err);
	}

	public function testWithoutSshTargetItRefuses(): void
	{
		[ $rc, , $err ] = $this->smoke('pro', [], true, false);
		self::assertSame(2, $rc);
		self::assertStringContainsString('SSH_TARGET is required', $err);
	}

	public function testWithoutTheSshBinaryItRefuses(): void
	{
		mkdir($this->dir . '/empty');
		[ $rc, , $err ] = $this->smoke('pro', [], false);
		self::assertSame(2, $rc);
		self::assertStringContainsString('ssh did not run', $err);
	}

	public function testAnUnknownEditionIsAUsageError(): void
	{
		[ $rc, , $err ] = $this->smoke('enterprise');
		self::assertSame(2, $rc);
		self::assertStringContainsString('usage: stand-cli-token-smoke', $err);
	}
}

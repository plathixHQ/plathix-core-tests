<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * `ci-full-run` on temporary git repositories and a fake `act`:
 *  - a red run writes `<key>.md` to the status branch with the main SHA and the job names, and the token is masked;
 *  - the next green run removes the file; a green run without a file adds no commit;
 *  - no act is a broken launch (exit 2) and no report is written; an unknown key is a usage error; missing configuration is a broken launch;
 *  - several keys: a red run does not fail the launch, a broken launch does; the command does not enumerate the jobs or steps of ci.yml.
 */
final class CiFullRunTest extends TestCase
{
	private const FAKE_ACT = <<<'PHP'
#!%s
<?php
$php = getenv('FAKE_ACT_PHP') ?: 'succeeded';
echo "[ci.yml/php (8.1)] 🏁  Job $php\n";
echo "[ci.yml/js] 🏁  Job succeeded\n";
echo "secret x-access-token:LEAK@github.com\n";
exit($php === 'succeeded' ? 0 : 1);
PHP;

	private string $dir;

	private string $sha;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-cfr-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/bin', 0700, true);
		$this->git([ 'init', '-q', '--bare', $this->dir . '/status.git' ]);
		$this->git([ 'init', '-q', '--bare', $this->dir . '/source.git' ]);
		$seed = $this->dir . '/seed';
		$this->git([ 'clone', '-q', $this->dir . '/source.git', $seed ]);
		mkdir($seed . '/.github/workflows', 0700, true);
		file_put_contents($seed . '/.github/workflows/ci.yml', "name: CI\non: workflow_dispatch\njobs: {}\n");
		$this->git([ 'checkout', '-q', '-b', 'main' ], $seed);
		$this->git([ 'add', '-A' ], $seed);
		$this->git([ '-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-q', '-m', 'init' ], $seed);
		$this->git([ 'push', '-q', 'origin', 'main' ], $seed);
		$this->sha = trim($this->git([ 'rev-parse', 'HEAD' ], $seed));
		file_put_contents($this->dir . '/bin/act', sprintf(self::FAKE_ACT, PHP_BINARY) . "\n");
		chmod($this->dir . '/bin/act', 0755);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/** @param list<string> $args */
	private function git(array $args, ?string $cwd = null): string
	{
		$cmd = 'git ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
		$cwd !== null && $cmd = 'cd ' . escapeshellarg($cwd) . ' && ' . $cmd;

		return (string) shell_exec($cmd);
	}

	/**
	 * @param list<string>         $keys
	 * @param array<string,string> $extra
	 * @return array{0:int,1:string}
	 * @phpstan-impure
	 */
	private function runScript(array $keys, string $php = 'succeeded', ?string $act = null, array $extra = []): array
	{
		[ $rc, $out, $err ] = CoreBin::run('ci-full-run', $keys, array_merge([
			'CI_FULL_RUN_ACT'        => $act ?? $this->dir . '/bin/act',
			'CI_FULL_RUN_SOURCE_URL' => $this->dir . '/source.git',
			'CI_STATUS_REMOTE'       => $this->dir . '/status.git',
			'CI_STATUS_KEY'          => '/nonexistent',
			'FAKE_ACT_PHP'           => $php,
			'TMPDIR'                 => $this->dir,
		], $extra));

		return [ $rc, $out . $err ];
	}

	/** @return list<string> files of the status branch, empty when the branch does not exist */
	private function statusFiles(): array
	{
		TempTree::remove($this->dir . '/chk');
		$out = shell_exec('git clone -q ' . escapeshellarg($this->dir . '/status.git') . ' ' . escapeshellarg($this->dir . '/chk') . ' -b ci-status 2>&1; echo rc=$?');
		if (! str_contains((string) $out, 'rc=0')) {
			return [];
		}
		$files = array_values(array_diff(scandir($this->dir . '/chk') ?: [], [ '.', '..', '.git' ]));
		sort($files);

		return $files;
	}

	private function commits(): int
	{
		return (int) trim($this->git([ 'rev-list', '--count', 'ci-status' ], $this->dir . '/status.git'));
	}

	public function testRedRunWritesAReportWithTheShaTheJobsAndAMaskedToken(): void
	{
		[ $rc, $out ] = $this->runScript([ 'free' ], 'failed');
		self::assertSame(1, $rc, $out);
		self::assertSame([ 'free.md' ], $this->statusFiles());
		$report = (string) file_get_contents($this->dir . '/chk/free.md');
		self::assertStringContainsString($this->sha, $report);
		self::assertStringContainsString('- php (8.1): failed', $report);
		self::assertStringContainsString('- js: succeeded', $report);
		self::assertStringNotContainsString('LEAK', $report);
		self::assertStringContainsString('x-access-token:***@', $report);
	}

	public function testTheNextGreenRunRemovesTheReport(): void
	{
		self::assertSame(1, $this->runScript([ 'free' ], 'failed')[0]);
		[ $rc, $out ] = $this->runScript([ 'free' ]);
		self::assertSame(0, $rc, $out);
		self::assertNotContains('free.md', $this->statusFiles());
	}

	public function testAGreenRunWithoutAReportAddsNoCommit(): void
	{
		self::assertSame(1, $this->runScript([ 'free' ], 'failed')[0]);
		self::assertSame(0, $this->runScript([ 'free' ])[0]);
		$before = $this->commits();
		self::assertSame(0, $this->runScript([ 'free' ])[0]);
		self::assertSame($before, $this->commits());
	}

	public function testAMissingActIsABrokenLaunch(): void
	{
		[ $rc, $out ] = $this->runScript([ 'free' ], 'succeeded', $this->dir . '/bin/no-such-act');
		self::assertSame(2, $rc, $out);
		self::assertSame([], $this->statusFiles());
	}

	public function testAnUnknownKeyIsAUsageError(): void
	{
		[ $rc, $out ] = $this->runScript([ 'both' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('usage', $out);
	}

	public function testMissingConfigurationIsABrokenLaunchNotAGuess(): void
	{
		[ $rc, $out ] = $this->runScript([ 'free' ], 'succeeded', null, [ 'CI_FULL_RUN_SOURCE_URL' => '' ]);
		self::assertSame(2, $rc, $out);
		self::assertStringContainsString('CI_FULL_RUN_REPO_FREE', $out);
		[ $rc, $out ] = $this->runScript([ 'free' ], 'succeeded', null, [ 'CI_STATUS_REMOTE' => '' ]);
		self::assertSame(2, $rc, $out);
		self::assertStringContainsString('CI_STATUS_REMOTE is not set', $out);
	}

	public function testTheCommandDoesNotEnumerateCiJobs(): void
	{
		$text = (string) file_get_contents(dirname(\Plathix\DevBin\Support\CoreBin::script('ci-full-run')) . '/../src/ci-full-run.js');
		self::assertSame(0, preg_match('/e2e-full|plugin-check|release-zip|php \(8/', $text));
	}

	public function testSeveralKeysARedRunDoesNotBreakButABrokenLaunchDoes(): void
	{
		[ $rc, $out ] = $this->runScript([ 'free', 'pro' ], 'failed');
		self::assertSame(0, $rc, $out);
		self::assertSame([ 'free.md', 'pro.md' ], $this->statusFiles());
		[ $rc, $out ] = $this->runScript([ 'free', 'pro' ], 'succeeded', $this->dir . '/bin/no-such-act');
		self::assertSame(2, $rc, $out);
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Support\Process;

/**
 * Publication of a snapshot to a public mirror (`core-bin publish-snapshot publish|check-release`). The private and public
 * repositories are local bare repositories; the origin URL looks like GitHub (`insteadOf` is overridden), and GitHub API
 * responses are provided by a fake `gh` on PATH.
 */
final class MirrorPublishTest extends TestCase
{
	private string $base;
	private string $repo;
	private string $public;

	protected function setUp(): void
	{
		$this->base   = sys_get_temp_dir() . '/plx-mirror-' . bin2hex(random_bytes(4));
		$this->repo   = $this->base . '/private';
		$this->public = $this->base . '/public.git';
		mkdir($this->base . '/fakebin', 0700, true);
		$this->exec('git', 'init', '-q', '--bare', '-b', 'main', $this->base . '/origin.git');
		$this->exec('git', 'init', '-q', '--bare', '-b', 'main', $this->public);
		$seed = $this->base . '/seed';
		$this->exec('git', 'clone', '-q', $this->public, $seed);
		file_put_contents($seed . '/old.txt', "old\n");
		$this->git($seed, 'add', '-A');
		$this->commit($seed, 'seed');
		$this->git($seed, 'push', '-q', 'origin', 'HEAD:main');

		$this->exec('git', 'init', '-q', '-b', 'main', $this->repo);
		$this->git($this->repo, 'remote', 'add', 'origin', 'https://github.com/acme/private.git');
		$this->git($this->repo, 'config', 'url.file://' . $this->base . '/origin.git.insteadOf', 'https://github.com/acme/private.git');
		$this->put('main.php', "<?php\n");
		$this->put('gone.php', "<?php\n");
		$this->put('bin/build-profile.json', '{"top_dir":"prod"}');
		$this->put('bin/publish-profile.json', (string) json_encode([
			'snapshot_paths' => [ 'main.php', 'gone.php' ],
			'never'          => [ 'bin' => 'assembled separately' ],
			'public_url'     => 'file://' . $this->public,
			'committer'      => [ 'name' => 'Publisher', 'email' => 'publisher@example.invalid' ],
		]));
		$this->git($this->repo, 'add', '-A');
		$this->commit($this->repo, 'init');
		$this->git($this->repo, 'push', '-q', 'origin', 'main');
		file_put_contents($this->base . '/message.txt', "Add the main file\n\nBody.\n");
		file_put_contents($this->base . '/rules.json', (string) json_encode([ 'classes' => [ [ 'message' => 'forbidden name', 'pattern' => 'acme-private', 'ignore_case' => true ] ] ]));
		$this->ci('failure');
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->base);
	}

	private function exec(string ...$cmd): string
	{
		$r = Process::run(array_values($cmd));
		self::assertSame(0, $r['code'], implode(' ', $cmd) . ': ' . $r['output']);
		return trim($r['output']);
	}

	private function git(string $dir, string ...$args): string
	{
		return $this->exec('git', '-C', $dir, ...$args);
	}

	private function commit(string $dir, string $msg): void
	{
		$this->git($dir, '-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-q', '-m', $msg);
	}

	private function put(string $rel, string $text): void
	{
		$path = $this->repo . '/' . $rel;
		if (! is_dir(dirname($path))) {
			mkdir(dirname($path), 0700, true);
		}
		file_put_contents($path, $text);
	}

	/** Fake `gh api`: the commit status for the `main-guard` context with the given state (success, failure, pending). */
	private function ci(string $state): void
	{
		$json = (string) json_encode([ 'statuses' => [ [ 'context' => 'main-guard', 'state' => $state, 'target_url' => 'https://ci.example.invalid/1' ] ] ]);
		file_put_contents($this->base . '/fakebin/gh', "#!/bin/sh\nprintf '%s' '" . $json . "'\n");
		chmod($this->base . '/fakebin/gh', 0700);
	}

	/**
	 * @param list<string>         $extra
	 * @param array<string,string> $env
	 * @return array{0:int,1:string,2:string}
	 */
	private function cmd(string $sub, string $target, array $extra = [], array $env = []): array
	{
		$args = array_merge([ $sub, $this->repo, $target ], $extra, [ '--clone=' . $this->base . '/clone' ]);
		return CoreBin::run('publish-snapshot', $args, array_merge([
			'PATH'           => $this->base . '/fakebin:' . (string) getenv('PATH'),
			'PLX_GATES_PATH' => dirname(__DIR__) . '/bin',
		], $env));
	}

	/**
	 * @param list<string>         $extra
	 * @param array<string,string> $env
	 * @return array{0:int,1:string,2:string}
	 */
	private function publish(array $extra = [], array $env = []): array
	{
		self::assertSame(0, $this->cmd('stage', $this->base . '/stage')[0]);
		return $this->cmd('publish', $this->base . '/stage', [ '--message=' . $this->base . '/message.txt', '--message-rules=' . $this->base . '/rules.json', ...$extra ], $env);
	}

	private function publicFile(string $rel): string
	{
		$this->exec('git', '-C', $this->base . '/clone', 'fetch', '-q', 'origin', 'main');
		$r = Process::run([ 'git', '-C', $this->base . '/clone', 'show', 'origin/main:' . $rel ]);
		return $r['code'] === 0 ? $r['output'] : '';
	}

	public function testARedCiStopsThePublicationButADryRunOnlyReportsIt(): void
	{
		[ $rc, $out, $err ] = $this->publish([ '--dry-run' ]);
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('DRY-RUN=', $out);
		self::assertStringContainsString('publication would be stopped', $err);
		[ $rc, , $err ] = $this->publish();
		self::assertSame(1, $rc);
		self::assertStringContainsString('BLOCKED: CI', $err);
	}

	public function testThePublicMainBecomesTheSnapshotWithTheSourceTrailer(): void
	{
		$this->ci('success');
		[ $rc, $out, $err ] = $this->publish();
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('PUBLISHED=', $out);
		$source = $this->git($this->repo, 'rev-parse', 'HEAD');
		self::assertStringContainsString('Private-Source-SHA: ' . $source, $this->git($this->public, 'log', '-1', '--format=%B', 'main'));
		self::assertSame("<?php\n", $this->publicFile('main.php'));
		self::assertSame('', $this->publicFile('old.txt'), 'the snapshot replaces the public tree, deletions included');
		self::assertSame('Publisher', $this->git($this->public, 'log', '-1', '--format=%an', 'main'));

		self::assertStringContainsString('NO-CHANGES=', $this->publish()[1]);

		$this->git($this->repo, 'rm', '-q', 'gone.php');
		$profile = (array) json_decode((string) file_get_contents($this->repo . '/bin/publish-profile.json'), true);
		$profile['snapshot_paths'] = [ 'main.php' ];
		file_put_contents($this->repo . '/bin/publish-profile.json', (string) json_encode($profile));
		$this->git($this->repo, 'add', '-A');
		$this->commit($this->repo, 'drop');
		$this->git($this->repo, 'push', '-q', 'origin', 'main');
		self::assertSame(0, $this->publish()[0]);
		self::assertSame('', $this->publicFile('gone.php'));
	}

	public function testTheSkipIsExplicitAndLogged(): void
	{
		[ $rc, , $err ] = $this->publish([], [ 'PLX_PUBLISH_SKIP_CI_GATE' => '1' ]);
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('check BYPASSED (PLX_PUBLISH_SKIP_CI_GATE=1)', $err);
	}

	public function testTheMessageMustSayWhatChangedAndPassTheRules(): void
	{
		$this->ci('success');
		file_put_contents($this->base . '/message.txt', "Update: things\n");
		self::assertSame(1, $this->publish()[0]);
		file_put_contents($this->base . '/message.txt', "Add a file\n\nFrom acme-private.\n");
		[ $rc, , $err ] = $this->publish();
		self::assertSame(1, $rc);
		self::assertStringContainsString('forbidden name', $err);
	}

	public function testOnlyACleanMainEqualToOriginWithItsOwnSnapshotIsPublished(): void
	{
		$this->ci('success');
		self::assertSame(0, $this->cmd('stage', $this->base . '/stage')[0]);
		$this->put('main.php', "<?php // more\n");
		$this->git($this->repo, 'add', '-A');
		$this->commit($this->repo, 'local only');
		[ $rc, , $err ] = $this->cmd('publish', $this->base . '/stage', [ '--message=' . $this->base . '/message.txt', '--message-rules=' . $this->base . '/rules.json' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('origin/main', $err);
		$this->git($this->repo, 'push', '-q', 'origin', 'main');
		[ $rc, , $err ] = $this->cmd('publish', $this->base . '/stage', [ '--message=' . $this->base . '/message.txt', '--message-rules=' . $this->base . '/rules.json' ]);
		self::assertSame(1, $rc, 'the snapshot is of the previous commit');
		self::assertStringContainsString('rebuild the snapshot', $err);
		self::assertSame(0, $this->cmd('stage', $this->base . '/stage')[0]);
		file_put_contents($this->repo . '/main.php', "<?php // uncommitted\n");
		[ $rc, , $err ] = $this->cmd('publish', $this->base . '/stage', [ '--message=' . $this->base . '/message.txt', '--message-rules=' . $this->base . '/rules.json' ]);
		self::assertSame(1, $rc, 'a dirty working tree');
		self::assertStringContainsString('HEAD', $err);
		$this->git($this->repo, 'checkout', '-q', '--', 'main.php');
		$this->git($this->repo, 'checkout', '-q', '-b', 'side');
		self::assertSame(1, $this->publish()[0], 'not main');
	}

	public function testTheReleaseIsCutOnlyFromTheCommitOnThePublicMain(): void
	{
		$this->ci('success');
		self::assertSame(0, $this->publish()[0]);
		$source = $this->git($this->repo, 'rev-parse', 'HEAD');
		$zip    = function (string $info): string {
			$dir = $this->base . '/z' . bin2hex(random_bytes(2));
			mkdir($dir . '/prod', 0700, true);
			file_put_contents($dir . '/prod/BUILD_INFO', $info);
			$this->exec('sh', '-c', 'cd ' . escapeshellarg($dir) . ' && zip -qr r.zip prod');
			return $dir . '/r.zip';
		};
		[ $rc, $out, $err ] = $this->cmd('check-release', $zip("commit={$source}\ndirty=false\n"));
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('RELEASE-MATCHES=' . $source, $out);
		self::assertSame(1, $this->cmd('check-release', $zip('commit=' . str_repeat('a', 40) . "\ndirty=false\n"))[0]);
		self::assertSame(1, $this->cmd('check-release', $zip("commit={$source}\ndirty=true\n"))[0]);
		self::assertSame(1, $this->publish([ '--release-zip=' . $zip('commit=' . str_repeat('b', 40) . "\ndirty=false\n") ])[0], 'publish refuses a release ZIP of another commit');
	}
}

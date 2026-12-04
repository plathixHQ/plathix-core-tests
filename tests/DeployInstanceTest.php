<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * `deploy-instance` (core-bin): installation from a secrets file; the `scp_unzip` method replaces the live plugin with a
 * pre-replacement check and rollback. `sshpass` is a stub: `scp` puts the archive in the “machine” directory, `ssh … sh -s -- args`
 * executes the received script locally against the fake `wp_path`; `curl` responds with the code from the environment; `unzip`,
 * `perl`, and `sh` are real.
 */
final class DeployInstanceTest extends TestCase
{
	private PluginTree $tree;
	private string $fake;
	private string $secrets;
	private string $site;

	protected function setUp(): void
	{
		$this->tree    = new PluginTree('plathix');
		$this->fake    = $this->tree->root . '/.fake';
		$this->secrets = $this->tree->root . '/.secrets';
		$this->site    = $this->tree->root . '/.site';
		mkdir($this->fake, 0777, true);
		mkdir($this->secrets, 0777, true);
		mkdir($this->site . '/wp-content/plugins/plathix', 0777, true);
		file_put_contents($this->site . '/wp-content/plugins/plathix/plathix.php', "<?php // old\n");
		$this->stub(
			'sshpass',
			"#!/bin/sh\nshift\ntool=\"\$1\"; shift\nwhile [ \"\$1\" = -o ]; do shift 2; done\n"
			. "if [ \"\$tool\" = scp ]; then echo \"scp \$SSHPASS\" >> \"\$FAKE_DIR/log\"; [ -n \"\$FAKE_SCP_FAIL\" ] && exit 1; cp \"\$1\" \"\${2#*:}\"; exit 0; fi\n"
			. "shift\nexec \"\$@\"\n"
		);
		$this->stub('curl', "#!/bin/sh\nprintf '%s' \"\${FAKE_HTTP:-200}\"\n");
		foreach ([ 'unzip', 'sh', 'cat', 'perl', 'mv', 'rm', 'mkdir', 'rmdir', 'sed', 'head', 'cp' ] as $tool) {
			$path = trim((string) shell_exec('command -v ' . $tool));
			self::assertNotSame('', $path, $tool . ' is required by the test');
			symlink($path, $this->fake . '/' . $tool);
		}
		file_put_contents($this->secrets . '/wp_env_prod', "method=scp_unzip\nurl=https://site.example\nhost=h.example\nuser=u\npass=p=w d\nwp_path={$this->site}\n");
	}

	protected function tearDown(): void
	{
		$this->tree->remove();
	}

	private function stub(string $name, string $body): void
	{
		file_put_contents($this->fake . '/' . $name, $body);
		chmod($this->fake . '/' . $name, 0755);
	}

	/** @param array<string,string> $files path in the archive → text */
	private function zip(array $files, string $rel = 'builds/plathix-latest.zip'): string
	{
		$path = $this->tree->root . '/' . $rel;
		if (! is_dir(dirname($path))) {
			mkdir(dirname($path), 0777, true);
		}
		$zip = new \ZipArchive();
		self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
		foreach ($files as $name => $text) {
			$zip->addFromString($name, $text);
		}
		$zip->close();
		return $path;
	}

	/**
	 * @param array<string,string> $env
	 * @return array{0:int,1:string,2:string}
	 */
	private function deploy(string $id, string $zip, array $env = []): array
	{
		return CoreBin::run('deploy-instance', [ $this->tree->root, $id, $zip ], array_merge([
			'PATH'                     => $this->fake,
			'FAKE_DIR'                 => $this->fake,
			'PLATHIX_SECRETS_DIR'      => $this->secrets,
			'PLX_DEPLOY_SKIP_CI_CHECK' => '1',
			'TMPDIR'                   => $this->site,
		], $env));
	}

	private function live(): string
	{
		return (string) file_get_contents($this->site . '/wp-content/plugins/plathix/plathix.php');
	}

	public function testANewBuildReplacesTheLivePluginAndKeepsTheOldOne(): void
	{
		$zip = $this->zip([ 'plathix/plathix.php' => "<?php // new\n", 'plathix/BUILD_INFO' => "commit=abc\n" ]);
		[ $rc, $out, $err ] = $this->deploy('prod', $zip);
		self::assertSame(0, $rc, $out . $err);
		self::assertSame("<?php // new\n", $this->live());
		self::assertMatchesRegularExpression('/SWAP_MODE=(exchange|rename2)/', $out);
		self::assertStringContainsString('>> deployed_commit=abc', $out);
		self::assertSame([ '.plathix-backup-old-' ], array_values(array_unique(array_map(
			static fn (string $n): string => (string) preg_replace('/\d+$/', '', $n),
			array_values(array_filter(scandir($this->site . '/wp-content/plugins') ?: [], static fn (string $n): bool => str_starts_with($n, '.plathix')))
		))));
		self::assertStringContainsString('scp p=w d', (string) file_get_contents($this->fake . '/log'), 'password — value after the first `=`, including the space');
	}

	public function testABuildWithoutTheMainFileNeverTouchesTheLivePlugin(): void
	{
		$zip = $this->zip([ 'plathix/other.php' => "<?php\n" ]);
		[ $rc, $out, $err ] = $this->deploy('prod', $zip);
		self::assertSame(1, $rc);
		self::assertStringContainsString('PRECHECK_FAILED=main-file', $out);
		self::assertStringContainsString('the live plugin was not touched.', $err);
		self::assertSame("<?php // old\n", $this->live());
	}

	public function testA5xxAfterTheSwapRollsBackToTheOldPlugin(): void
	{
		$zip = $this->zip([ 'plathix/plathix.php' => "<?php // broken\n" ]);
		[ $rc, $out, $err ] = $this->deploy('prod', $zip, [ 'FAKE_HTTP' => '500' ]);
		self::assertSame(1, $rc);
		self::assertMatchesRegularExpression('/ROLLBACK=(exchange|rename2)/', $out);
		self::assertStringContainsString('deployment rolled back to the previous', $err);
		self::assertSame("<?php // old\n", $this->live());
	}

	public function testTheStandMethodNeedsItsFieldsAndUnknownMethodsOrIdsAreRefused(): void
	{
		$zip = $this->zip([ 'plathix/plathix.php' => "<?php\n" ]);
		file_put_contents($this->secrets . '/wp_env_stand', "method=wp_cli\nssh=u@h\n");
		[ $rc, , $err ] = $this->deploy('stand', $zip);
		self::assertSame(2, $rc);
		self::assertStringContainsString('plugin_root, container', $err);
		file_put_contents($this->secrets . '/wp_env_free', "Site acc URL: https://x\n");
		[ $rc, , $err ] = $this->deploy('free', $zip);
		self::assertSame(2, $rc);
		self::assertStringContainsString('method', $err);
		[ $rc, , $err ] = $this->deploy('nope', $zip);
		self::assertSame(2, $rc);
		self::assertStringContainsString('known:', $err);
		self::assertFileDoesNotExist($this->fake . '/log');
	}

	public function testAnUndeliveredZipIsRefusedBeforeAnyCopy(): void
	{
		$zip = $this->zip([ 'plathix/plathix.php' => "<?php // new\n" ], 'stage/candidate.zip');
		[ $rc, , $err ] = $this->deploy('prod', $zip);
		self::assertSame(1, $rc);
		self::assertStringContainsString('DEPLOY BLOCKED', $err);
		self::assertFileDoesNotExist($this->fake . '/log');
		self::assertSame("<?php // old\n", $this->live());
	}
}

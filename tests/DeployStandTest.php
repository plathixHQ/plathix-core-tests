<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * `deploy-stand` (core-bin): installs the ZIP delivered by the build on the stand and proves that it is the one installed. `scp` and `ssh` —
 * stubs in PATH: `scp` writes a log, `ssh` reads the installation script from stdin and responds with markers, and for reading
 * BUILD_INFO prints the `deployed` file; `unzip` is real.
 */
final class DeployStandTest extends TestCase
{
	private PluginTree $tree;
	private string $fake;

	protected function setUp(): void
	{
		$this->tree = new PluginTree('plathix');
		$this->fake = $this->tree->root . '/.fake';
		mkdir($this->fake, 0777, true);
		$this->stub('scp', "#!/bin/sh\necho \"scp \$*\" >> \"\$FAKE_DIR/log\"\nexit \${FAKE_SCP_RC:-0}\n");
		$this->stub(
			'ssh',
			"#!/bin/sh\ncase \"\$2\" in\n  *'sh -s') cat > \"\$FAKE_DIR/script\"; echo PLUGIN_ACTIVE=1; exit \${FAKE_INSTALL_RC:-0} ;;\n"
			. "  *BUILD_INFO) cat \"\$FAKE_DIR/deployed\" ;;\nesac\n"
		);
		foreach ([ 'unzip', 'sh', 'cat' ] as $tool) {
			$path = trim((string) shell_exec('command -v ' . $tool));
			self::assertNotSame('', $path, $tool . ' is required by the test');
			symlink($path, $this->fake . '/' . $tool);
		}
		$this->zip('builds/plathix-latest.zip', "commit=abc\n");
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

	private function zip(string $rel, ?string $buildInfo): string
	{
		$path = $this->tree->root . '/' . $rel;
		if (! is_dir(dirname($path))) {
			mkdir(dirname($path), 0777, true);
		}
		$zip = new \ZipArchive();
		self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
		$zip->addFromString('plathix/plathix.php', "<?php\n");
		if ($buildInfo !== null) {
			$zip->addFromString('plathix/BUILD_INFO', $buildInfo);
		}
		$zip->close();
		return $path;
	}

	/**
	 * @param array<string,string> $env
	 * @return array{0:int,1:string,2:string}
	 */
	private function deploy(string $zip, array $env = []): array
	{
		return CoreBin::run('deploy-stand', [ $this->tree->root, $zip ], array_merge([
			'PATH'                      => $this->fake,
			'FAKE_DIR'                  => $this->fake,
			'PLATHIX_STAND_SSH'         => 'user@stand.example',
			'PLATHIX_STAND_PLUGIN_ROOT' => '/srv/plugins/',
			'PLATHIX_STAND_CONTAINER'   => 'wp',
		], $env));
	}

	public function testTheDeliveredZipIsInstalledAndItsBuildInfoIsVerified(): void
	{
		file_put_contents($this->fake . '/deployed', "commit=abc\n");
		[ $rc, $out, $err ] = $this->deploy($this->tree->root . '/builds/plathix-latest.zip');
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('INSTALL_VERIFIED=1', $out);
		self::assertStringContainsString('user@stand.example:/srv/plugins/.plathix-stand-deploy.zip', (string) file_get_contents($this->fake . '/log'));
		$script = (string) file_get_contents($this->fake . '/script');
		self::assertStringContainsString('plugin install /var/www/html/wp-content/plugins/.plathix-stand-deploy.zip --force', $script);
		self::assertStringContainsString('plugin activate plathix', $script);
	}

	public function testAnotherBuildInTheContainerIsAFailure(): void
	{
		file_put_contents($this->fake . '/deployed', "commit=old\n");
		[ $rc, $out ] = $this->deploy($this->tree->root . '/builds/plathix-latest.zip');
		self::assertSame(1, $rc);
		self::assertStringContainsString('INSTALL_VERIFIED=0', $out);
	}

	public function testAZipOutsideBuildsIsRefusedUnlessTheOperatorSaysSo(): void
	{
		$elsewhere = $this->zip('stage/candidate.zip', "commit=abc\n");
		file_put_contents($this->fake . '/deployed', "commit=abc\n");
		[ $rc, , $err ] = $this->deploy($elsewhere);
		self::assertSame(1, $rc);
		self::assertStringContainsString('DEPLOY BLOCKED', $err);
		self::assertFileDoesNotExist($this->fake . '/log', 'refusal before copying to the stand');
		[ $rc, , $err ] = $this->deploy($elsewhere, [ 'PLX_DEPLOY_UNDELIVERED_OK' => '1' ]);
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('WARNING', $err);
	}

	public function testFailedCopyOrInstallIsAFailureAndActivationCanBeSkipped(): void
	{
		$zip = $this->tree->root . '/builds/plathix-latest.zip';
		file_put_contents($this->fake . '/deployed', "commit=abc\n");
		self::assertSame(1, $this->deploy($zip, [ 'FAKE_SCP_RC' => '1' ])[0]);
		self::assertSame(1, $this->deploy($zip, [ 'FAKE_INSTALL_RC' => '3' ])[0]);
		self::assertSame(0, $this->deploy($zip, [ 'PLATHIX_STAND_ACTIVATE_AFTER_DEPLOY' => '0' ])[0]);
		self::assertStringNotContainsString('plugin activate', (string) file_get_contents($this->fake . '/script'));
	}

	public function testWithoutTheStandAddressOrAZipNothingRuns(): void
	{
		[ $rc, , $err ] = $this->deploy($this->tree->root . '/builds/plathix-latest.zip', [ 'PLATHIX_STAND_SSH' => '' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('PLATHIX_STAND_SSH', $err);
		self::assertSame(2, $this->deploy($this->tree->root . '/builds/none.zip')[0]);
		self::assertSame(2, CoreBin::run('deploy-stand', [])[0]);
		self::assertFileDoesNotExist($this->fake . '/log');
	}
}

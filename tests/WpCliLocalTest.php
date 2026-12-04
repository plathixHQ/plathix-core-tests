<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * WP-CLI repository selection: `vendor/bin/wp`, then the local phar, then the system `wp`. Stub scripts print
 * their arguments and environment, so selection and argument passing are tested, not WP-CLI itself.
 */
final class WpCliLocalTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/plx-wpcli-' . bin2hex(random_bytes(4));
		mkdir($this->root, 0700);
		putenv('WP_CLI_BIN');
	}

	protected function tearDown(): void
	{
		putenv('WP_CLI_ROOT');
		putenv('WP_CLI_BIN');
		TempTree::remove($this->root);
	}

	private function stub(string $rel, string $body): void
	{
		@mkdir(dirname($this->root . '/' . $rel), 0700, true);
		file_put_contents($this->root . '/' . $rel, $body);
		chmod($this->root . '/' . $rel, 0755);
	}

	/**
	 * @param list<string> $args
	 * @param array<string,string> $env
	 * @return array{0:int,1:string,2:string}
	 */
	private function wp(array $args, array $env = []): array
	{
		return CoreBin::run('wp-cli-local', $args, array_merge([ 'WP_CLI_ROOT' => $this->root, 'PATH' => '/usr/bin:/bin' ], $env));
	}

	public function testComposerBinaryIsPreferredAndArgumentsPassThroughUnchanged(): void
	{
		$this->stub('vendor/bin/wp', "#!/bin/sh\necho \"composer:\$*\"\nexit 3\n");
		$this->stub('.local-tools/wp-cli/wp-cli.phar', "<?php echo 'phar';");
		[ $rc, $out ] = $this->wp([ 'i18n', 'make-pot', '--slug=x y' ]);
		self::assertSame(3, $rc, 'the WP-CLI exit code is returned unchanged');
		self::assertSame("composer:i18n make-pot --slug=x y\n", $out);
	}

	public function testLocalPharIsUsedWithThePathOptionAndItsOwnPackagesDirectory(): void
	{
		file_put_contents($this->root . '/p.php', '');
		$this->stub('.local-tools/wp-cli/wp-cli.phar', "<?php echo implode(' ', array_slice(\$argv, 1)), '|', getenv('WP_CLI_PACKAGES_DIR');");
		[ $rc, $out ] = $this->wp([ 'i18n', '--help' ]);
		self::assertSame(0, $rc);
		self::assertSame('--path=' . $this->root . ' i18n --help|' . $this->root . '/.local-tools/wp-cli/packages', $out);
		self::assertDirectoryExists($this->root . '/.local-tools/wp-cli/packages');
	}

	public function testSystemWpIsLastResortAndWarns(): void
	{
		$bin = $this->root . '/sysbin';
		mkdir($bin);
		file_put_contents($bin . '/wp', "#!/bin/sh\necho \"system:\$*\"\n");
		chmod($bin . '/wp', 0755);
		[ $rc, $out, $err ] = $this->wp([ '--version' ], [ 'PATH' => $bin . ':/usr/bin:/bin' ]);
		self::assertSame(0, $rc);
		self::assertSame('system:--path=' . $this->root . " --version\n", $out);
		self::assertStringContainsString("Warning: using system 'wp'", $err);
	}

	public function testNoWpCliAtAllIsRefused(): void
	{
		[ $rc, , $err ] = $this->wp([ '--version' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('No local WP-CLI installation found.', $err);
	}

	public function testExplicitWpCliBinOverridesTheChoice(): void
	{
		$this->stub('vendor/bin/wp', "#!/bin/sh\necho composer\n");
		$this->stub('mine', "#!/bin/sh\necho \"mine:\$*\"\n");
		[ , $out ] = $this->wp([ 'x' ], [ 'WP_CLI_BIN' => $this->root . '/mine' ]);
		self::assertSame("mine:x\n", $out);
	}
}

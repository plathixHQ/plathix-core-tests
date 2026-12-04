<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\ZipComposition\Command;

/**
 * Delivery composition by profile: blocked paths, roles, required files, allow list, empty JS. ZIPs are real archives.
 */
final class ZipCompositionCommandTest extends TestCase
{
	private string $dir;

	private PluginTree $tree;

	protected function setUp(): void
	{
		$this->dir  = sys_get_temp_dir() . '/plx-zipcomp-' . bin2hex(random_bytes(4));
		$this->tree = new PluginTree('plathix');
		mkdir($this->dir, 0700);
		$this->profile([]);
		$this->tree->put('composer.lock', (string) json_encode([ 'packages' => [ [ 'name' => 'acme/lib' ] ] ]));
	}

	protected function tearDown(): void
	{
		$this->tree->remove();
		TempTree::remove($this->dir);
	}

	/** @param array<string,mixed> $override */
	private function profile(array $override): void
	{
		$zip = array_merge([
			'blocked_paths'     => [ '^docs/', '^tests/', '^composer\\.lock$' ],
			'dev_only_dirs'     => [ 'src/PhpstanRules' ],
			'build_only_paths'  => [ 'vendor/scoper-autoload.php' ],
			'required_files'    => [ 'plathix.php', 'readme.txt' ],
			'required_patterns' => [ '^static/presets/[^/]+/preset\\.md$' ],
			'allowed_files'     => [ 'plathix.php', 'readme.txt', 'uninstall.php' ],
			'allowed_dirs'      => [ 'assets/', 'static/', 'src/', 'includes/' ],
			'assets_js_required' => true,
		], $override);
		$this->tree->put('bin/zip-profile.json', (string) json_encode($zip));
	}

	/** @return array<string,string> */
	private function clean(): array
	{
		return [
			'plathix.php' => '<?php', 'readme.txt' => 'r', 'uninstall.php' => '<?php',
			'assets/js/app.js' => 'x', 'static/presets/a/preset.md' => 'p', 'src/Core.php' => '<?php',
			'vendor/autoload.php' => '<?php', 'vendor/composer/installed.json' => '{}', 'vendor/acme/lib/Lib.php' => '<?php',
		];
	}

	/** @param array<string,string> $files */
	private function zip(array $files, string $prefix = 'plathix/'): string
	{
		$path = $this->dir . '/a.zip';
		$zip  = new \ZipArchive();
		$zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
		$zip->addEmptyDir($prefix . 'assets');
		foreach ($files as $rel => $text) {
			$zip->addFromString($prefix . $rel, $text);
		}
		$zip->close();
		return $path;
	}

	/** @return array{0:int,1:string} */
	private function check(string $zip): array
	{
		[ $rc, , $err ] = CommandRunner::run(new Command(), [ $this->tree->root, $zip ]);
		return [ $rc, $err ];
	}

	/** @param array<string,string> $extra */
	private function with(array $extra): string
	{
		return $this->zip(array_merge($this->clean(), $extra));
	}

	public function testCleanArtifactPassesAndDirectoryEntriesAreIgnored(): void
	{
		self::assertSame([ 0, '' ], $this->check($this->zip($this->clean())));
	}

	public function testBlockedPathIsALeakAtTheOutputGate(): void
	{
		[ $rc, $err ] = $this->check($this->with([ 'docs/notes.md' => 'x' ]));
		self::assertSame(1, $rc);
		self::assertStringContainsString("'plathix/docs/notes.md' matches the blocked path", $err);
	}

	public function testDevOnlyDirectoryInsideAnAllowedDirectoryIsStillALeak(): void
	{
		[ $rc, $err ] = $this->check($this->with([ 'src/PhpstanRules/Rule.php' => '<?php' ]));
		self::assertSame(1, $rc);
		self::assertStringContainsString("has the build/dev-only role 'src/PhpstanRules'", $err);
		self::assertStringNotContainsString('allow list', $err, 'directory is allowed, specifically caught by the role');
	}

	public function testBuildOnlyPathIsALeak(): void
	{
		[ $rc, $err ] = $this->check($this->with([ 'vendor/scoper-autoload.php' => '<?php' ]));
		self::assertSame(1, $rc);
		self::assertStringContainsString("role 'vendor/scoper-autoload.php'", $err);
	}

	public function testFileOutsideTheAllowListIsALeak(): void
	{
		[ $rc, $err ] = $this->check($this->with([ '.env' => 'SECRET=1' ]));
		self::assertSame(1, $rc);
		self::assertStringContainsString("'plathix/.env' is not in the shipped ZIP's allow list (whitelist gate)", $err);
		self::assertStringContainsString('add it to the build excludes (bin/build-profile.json)', $err, 'the refusal says where the file is classified');
	}

	public function testVendorIsAllowedByContentOfTheLockOnly(): void
	{
		[ $rc, $err ] = $this->check($this->with([ 'vendor/stray/dev/Tool.php' => '<?php' ]));
		self::assertSame(1, $rc);
		self::assertStringContainsString("'plathix/vendor/stray/dev/Tool.php' is not in the shipped", $err);
		self::assertStringNotContainsString('vendor/acme/lib', $err);
	}

	public function testMissingRequiredFileAndPatternAreReported(): void
	{
		$files = $this->clean();
		unset($files['readme.txt'], $files['static/presets/a/preset.md']);
		[ $rc, $err ] = $this->check($this->zip($files));
		self::assertSame(1, $rc);
		self::assertStringContainsString('required file missing: plathix/readme.txt', $err);
		self::assertStringContainsString('no file matches the required pattern', $err);
	}

	public function testZeroByteJsAndMissingJsAreReported(): void
	{
		[ $rc, $err ] = $this->check($this->with([ 'assets/js/empty.js' => '' ]));
		self::assertSame(1, $rc);
		self::assertStringContainsString('EMPTY JS: zero-byte JS bundle in the archive: plathix/assets/js/empty.js', $err);
		$files = $this->clean();
		unset($files['assets/js/app.js']);
		[ $rc, $err ] = $this->check($this->zip($files));
		self::assertSame(1, $rc);
		self::assertStringContainsString('EMPTY ASSETS', $err);
		$this->profile([ 'assets_js_required' => false ]);
		self::assertSame(0, $this->check($this->zip($files))[0], 'missing JS is allowed when not required');
	}

	public function testEntriesOutsideThePluginDirectoryAreALeak(): void
	{
		[ $rc, $err ] = $this->check($this->zip($this->clean(), 'other/'));
		self::assertSame(1, $rc);
		self::assertStringContainsString('is outside the plugin directory', $err);
	}

	public function testMissingZipSectionArtifactOrBadRegexAndArgumentsAreRefused(): void
	{
		$codes   = [];
		$codes[] = $this->check($this->dir . '/nope.zip')[0];
		$this->profile([ 'blocked_paths' => [ '(' ] ]);
		$codes[] = $this->check($this->zip($this->clean()))[0];
		unlink($this->tree->root . '/bin/zip-profile.json');
		$codes[] = $this->check($this->zip($this->clean()))[0];
		$codes[] = CommandRunner::run(new Command(), explode(',', 'only-one'))[0];
		self::assertSame([ 2, 2, 2, 2 ], $codes);
	}
}

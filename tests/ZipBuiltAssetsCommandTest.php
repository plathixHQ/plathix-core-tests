<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\ZipBuiltAssets\Command;

/**
 * Built assets in the package: what must be present is determined by the repository tree (webpack entry points,
 * resources/css, static/img), while which rules are enabled is determined by the composition profile flags. The repository and ZIP are real, and node is real.
 */
final class ZipBuiltAssetsCommandTest extends TestCase
{
	private string $dir;

	private PluginTree $tree;

	protected function setUp(): void
	{
		$this->dir  = sys_get_temp_dir() . '/plx-zipasset-' . bin2hex(random_bytes(4));
		$this->tree = new PluginTree('plathix');
		mkdir($this->dir, 0700);
		$this->flags([ 'webpack_entries_required' => true, 'css_from_resources' => true, 'static_img_required' => true ]);
		$this->tree->put('webpack.config.js', "module.exports = { entry: { admin: './a.js', theme: './t.css' } };\n");
		$this->tree->put('resources/css/base.css', 'x');
		$this->tree->put('static/img/logo.png', 'x');
		$this->tree->put('static/img/sub/icon.svg', 'x');
	}

	protected function tearDown(): void
	{
		$this->tree->remove();
		TempTree::remove($this->dir);
	}

	/** @param array<string,mixed> $flags */
	private function flags(array $flags): void
	{
		$this->tree->put('bin/zip-profile.json', (string) json_encode($flags + [ 'allowed_dirs' => [] ]));
	}

	/** @return list<string> */
	private function complete(): array
	{
		return [ 'assets/js/admin.js', 'assets/css/theme.css', 'assets/css/base.css', 'static/img/logo.png', 'static/img/sub/icon.svg' ];
	}

	/** @param list<string> $files */
	private function zip(array $files): string
	{
		$path = $this->dir . '/a.zip';
		$zip  = new \ZipArchive();
		$zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
		foreach ($files as $rel) {
			$zip->addFromString('plathix/' . $rel, 'x');
		}
		$zip->close();
		return $path;
	}

	/**
	 * @param list<string> $files
	 * @return array{0:int,1:string}
	 */
	private function check(array $files): array
	{
		[ $rc, , $err ] = CommandRunner::run(new Command(), [ $this->tree->root, $this->zip($files) ]);
		return [ $rc, $err ];
	}

	public function testCompleteArtifactPassesAndACssOnlyEntryMayBeACssFile(): void
	{
		self::assertSame([ 0, '' ], $this->check($this->complete()));
	}

	public function testMissingWebpackEntryIsReportedByName(): void
	{
		[ $rc, $err ] = $this->check(array_values(array_diff($this->complete(), [ 'assets/js/admin.js' ])));
		self::assertSame(1, $rc);
		self::assertStringContainsString('ENTRY MISSING', $err);
		self::assertStringContainsString('admin', $err);
		self::assertStringNotContainsString('theme', $err);
	}

	public function testMissingResourceCssAndStaticImagesAreReported(): void
	{
		[ $rc, $err ] = $this->check(array_values(array_diff($this->complete(), [ 'assets/css/base.css', 'static/img/sub/icon.svg' ])));
		self::assertSame(1, $rc);
		self::assertStringContainsString('required CSS missing: plathix/assets/css/base.css', $err);
		self::assertStringContainsString('required image missing: plathix/static/img/sub/icon.svg', $err);
	}

	public function testDisabledRulesAreNotChecked(): void
	{
		$this->flags([ 'webpack_entries_required' => false, 'css_from_resources' => false, 'static_img_required' => false ]);
		self::assertSame(0, $this->check([ 'plathix.php' ])[0]);
	}

	public function testFunctionAndArrayWebpackConfigsAreSupported(): void
	{
		$this->tree->put('webpack.config.js', "module.exports = (env, argv) => [ { entry: { one: './1.js' } }, { entry: { two: './2.js' } } ];\n");
		self::assertSame(1, $this->check([ 'assets/js/one.js' ])[0], 'two missing');
		self::assertSame(0, $this->check([ 'assets/js/one.js', 'assets/css/two.css', 'assets/css/base.css', 'static/img/logo.png', 'static/img/sub/icon.svg' ])[0]);
	}

	public function testUnreadableOrEntrylessWebpackConfigIsARefusalNotASkip(): void
	{
		$codes   = [];
		$this->tree->put('webpack.config.js', "module.exports = { entry: './a.js' };\n");
		$codes[] = $this->check($this->complete())[0];
		$this->tree->put('webpack.config.js', "module.exports = { entry: {} };\n");
		$codes[] = $this->check($this->complete())[0];
		unlink($this->tree->root . '/webpack.config.js');
		$codes[] = $this->check($this->complete())[0];
		self::assertSame([ 2, 2, 2 ], $codes);
	}

	public function testMissingProfileArtifactAndArgumentsAreRefused(): void
	{
		$codes   = [];
		$codes[] = CommandRunner::run(new Command(), [ $this->tree->root, $this->dir . '/nope.zip' ])[0];
		unlink($this->tree->root . '/bin/zip-profile.json');
		$codes[] = $this->check($this->complete())[0];
		$codes[] = CommandRunner::run(new Command(), explode(',', 'only-one'))[0];
		self::assertSame([ 2, 2, 2 ], $codes);
	}
}

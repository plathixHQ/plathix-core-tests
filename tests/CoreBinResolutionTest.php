<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Support\CoreBin as SupportCoreBin;

/** Where the product's core-bin is: Node's answer from the product root — its own node_modules or the NODE_PATH a launcher sets. */
final class CoreBinResolutionTest extends TestCase
{
	private string $dir = '';

	/** @var array<string,string|false> */
	private array $saved = [];

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-corebin-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/product', 0777, true);
		foreach ([ 'CORE_BIN', 'NODE_PATH' ] as $name) {
			$this->saved[ $name ] = getenv($name);
			putenv($name);
		}
	}

	protected function tearDown(): void
	{
		foreach ($this->saved as $name => $value) {
			putenv(false === $value ? $name : $name . '=' . $value);
		}
		TempTree::remove($this->dir);
	}

	private function package(string $modules): string
	{
		mkdir($modules . '/plathix-core-bin/cmd', 0777, true);
		file_put_contents($modules . '/plathix-core-bin/package.json', '{"name":"plathix-core-bin","bin":{"probe":"cmd/probe.mjs"}}');
		file_put_contents($modules . '/plathix-core-bin/cmd/probe.mjs', '');

		return (string) realpath($modules . '/plathix-core-bin');
	}

	public function testTheProductsOwnNodeModulesAreFound(): void
	{
		$package = $this->package($this->dir . '/product/node_modules');
		self::assertSame($package . '/cmd/probe.mjs', SupportCoreBin::script('probe', $this->dir . '/product'));
	}

	public function testAProductWhoseToolsAreInstalledElsewhereIsFoundThroughNodePath(): void
	{
		$package = $this->package($this->dir . '/foundation/node_modules');
		putenv('NODE_PATH=' . $this->dir . '/foundation/node_modules');
		self::assertSame($package . '/cmd/probe.mjs', SupportCoreBin::script('probe', $this->dir . '/product'));
	}

	public function testWithoutAnInstallationTheLookupRefusesByName(): void
	{
		if (is_file(dirname(__DIR__, 2) . '/core-bin/package.json')) {
			self::markTestSkipped('the developer layout ../core-bin is present next to this repository');
		}
		$this->expectExceptionMessage('core-bin package not found');
		SupportCoreBin::script('probe', $this->dir . '/product');
	}
}

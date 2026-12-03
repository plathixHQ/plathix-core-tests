<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Plathix\DevBin\I18nCatalog\SyncCheck;

final class I18nCatalogSyncCheckTest extends TestCase
{
	/**
	 * @return array<string,array{0:string}>
	 */
	public static function editions(): array
	{
		return [ 'Free' => [ 'free' ], 'PRO' => [ 'pro' ] ];
	}

	#[DataProvider('editions')]
	#[Group('product-trees')]
	public function testCatalogOfRealProductMatchesGeneratorAndIsComplete(string $edition): void
	{
		$root = ProductTrees::$edition();
		self::assertSame([], ( new SyncCheck() )->check($root));
	}

	public function testGeneratorFailureIsAFailureNotAPass(): void
	{
		$tree = new PluginTree();
		$tree->put('bin/build-i18n.config.json', '{"text_domain":"plathix","locales":["ru_RU"]}');
		$tree->put('bin/build-i18n.sh', "#!/usr/bin/env bash\necho drift >&2\nexit 1\n");
		try {
			$failures = ( new SyncCheck() )->check($tree->root);
		} finally {
			$tree->remove();
		}
		self::assertCount(1, $failures);
		self::assertStringContainsString('not in sync', $failures[0]);
	}

	public function testMissingConfigCannotBeCheckedHonestly(): void
	{
		$tree = new PluginTree();
		$this->expectException(\RuntimeException::class);
		try {
			( new SyncCheck() )->check($tree->root);
		} finally {
			$tree->remove();
		}
	}
}

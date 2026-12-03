<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Plathix\DevBin\I18nCatalog\TrackedSet;

final class I18nCatalogTrackedSetTest extends TestCase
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
	public function testTrackedSetOfRealProductIsOnlyCanonicalCatalogs(string $edition): void
	{
		$root = ProductTrees::$edition();
		self::assertSame([], ( new TrackedSet() )->check($root));
	}

	public function testGitignoreThatListsExtensionsLeavesDerivedFilesAddable(): void
	{
		$old = "languages/*.pot\nlanguages/*.mo\nlanguages/plathix-ru_RU-*.json\n";
		self::assertNotSame([], ( new TrackedSet() )->notIgnored($old, 'plathix', 'ru_RU'));
	}

	public function testAllowListGitignoreIgnoresEverythingButTheCatalog(): void
	{
		$good = "languages/*\n!languages/plathix-[a-z][a-z]_[A-Z][A-Z].po\n";
		self::assertSame([], ( new TrackedSet() )->notIgnored($good, 'plathix', 'ru_RU'));
	}

	public function testMissingGitignoreCannotBeCheckedHonestly(): void
	{
		$tree = new PluginTree();
		$tree->put('bin/build-i18n.config.json', '{"text_domain":"plathix","locales":["ru_RU"]}');
		$this->expectException(\RuntimeException::class);
		try {
			( new TrackedSet() )->check($tree->root);
		} finally {
			$tree->remove();
		}
	}
}

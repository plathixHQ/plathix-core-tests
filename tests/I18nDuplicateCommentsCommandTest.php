<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\I18nDuplicateComments\Command as I18nDuplicateCommentsCommand;

final class I18nDuplicateCommentsCommandTest extends TestCase
{
	private PluginTree $tree;

	protected function setUp(): void
	{
		$this->tree = new PluginTree();
	}

	protected function tearDown(): void
	{
		$this->tree->remove();
	}

	public function testSameMsgidWithDifferentCommentsIsConflictWithFileAndLine(): void
	{
		$this->tree->put('src/a.php', "<?php\n/* translators: %s name */\n\$a = __( 'Hello %s', 'x' );\n/* translators: other text */\n\$b = __( 'Hello %s', 'x' );\n");
		[ $rc, , $err ] = CommandRunner::run(new I18nDuplicateCommentsCommand(), [ $this->tree->root . '/src' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString("DUPLICATE TRANSLATOR COMMENT for msgid ( 'Hello %s')", $err);
		self::assertStringContainsString('src/a.php:3: /* translators: %s name */', $err);
		self::assertStringContainsString('src/a.php:5: /* translators: other text */', $err);
	}

	public function testSameMsgidWithSameCommentIsClean(): void
	{
		$this->tree->put('src/a.php', "<?php\n/* translators: same */\n\$c = _e( 'Same', 'x' );\n/* translators: same */\n\$d = _e( 'Same', 'x' );\n");
		[ $rc ] = CommandRunner::run(new I18nDuplicateCommentsCommand(), [ $this->tree->root . '/src' ]);
		self::assertSame(0, $rc);
	}

	public function testTestFilesAreNotScanned(): void
	{
		$this->tree->put('src/__tests__/t.js', "/* translators: a */\n__( 'X', 'd' );\n/* translators: b */\n__( 'X', 'd' );\n");
		[ $rc ] = CommandRunner::run(new I18nDuplicateCommentsCommand(), [ $this->tree->root . '/src' ]);
		self::assertSame(0, $rc);
	}

	public function testSourceRootsComeFromRepoConfig(): void
	{
		$this->tree->put('bin/build-i18n.config.json', '{"source_paths":["src"]}');
		$this->tree->put('src/a.php', "<?php\n/* translators: a */\n__( 'X', 'd' );\n/* translators: b */\n__( 'X', 'd' );\n");
		[ $rc ] = CommandRunner::run(new I18nDuplicateCommentsCommand(), [ '--repo=' . $this->tree->root ]);
		self::assertSame(1, $rc);
	}

	public function testMissingRootAndNoArgumentsCannotBeCheckedHonestly(): void
	{
		[ $rc, , $err ] = CommandRunner::run(new I18nDuplicateCommentsCommand(), [ $this->tree->root . '/nope' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('source root not found', $err);
		[ $rc ] = CommandRunner::run(new I18nDuplicateCommentsCommand(), []);
		self::assertSame(2, $rc);
	}
}

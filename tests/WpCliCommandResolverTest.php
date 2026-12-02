<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Plathix\DevBin\WpCliCommands\Command as WpCliCommandListCommand;
use Plathix\DevBin\WpCliCommands\Resolver;

final class WpCliCommandResolverTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-wpcli-' . bin2hex(random_bytes(6));
		mkdir($this->dir, 0777, true);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	private function register(string $registration, string $class): void
	{
		file_put_contents($this->dir . '/Module.php', "<?php\n\$cmd = new FolderCommand();\n" . $registration . "\n");
		file_put_contents($this->dir . '/Commands.php', "<?php\n" . $class);
	}

	public function testWholeClassRegistrationTakesPublicMethodsWithSubcommandTagOrMethodName(): void
	{
		$this->register(
			"WP_CLI::add_command( 'plathix folder', \$cmd );",
			"class FolderCommand {\n\tpublic function __construct() {}\n\t/** @subcommand make-it */\n\tpublic function create() {}\n\tpublic function list_all() {}\n\tprivate function helper() {}\n\tprotected function inner() {}\n}\n"
		);
		self::assertSame(
			[ 'FolderCommand::create=make-it', 'FolderCommand::list_all=list_all' ],
			( new Resolver() )->resolve($this->dir)['lines']
		);
	}

	public function testSingleMethodRegistrationTakesOnlyThatMethod(): void
	{
		$this->register(
			"WP_CLI::add_command( 'plathix audit', [ new AuditCommand(), 'run' ] );",
			"class AuditCommand {\n\tpublic function run() {}\n\tpublic function other() {}\n}\n"
		);
		self::assertSame([ 'AuditCommand::run=run' ], ( new Resolver() )->resolve($this->dir)['lines']);
	}

	public function testRegisteredClassMissingFromTreeIsAWarningNotSilent(): void
	{
		file_put_contents($this->dir . '/Module.php', "<?php\nWP_CLI::add_command( 'x', new Ghost() );\n");
		$result = ( new Resolver() )->resolve($this->dir);
		self::assertSame([], $result['lines']);
		self::assertSame([ 'class Ghost not found in tree' ], $result['warnings']);
	}

	public function testListIsSortedAndCommandPrintsIt(): void
	{
		$this->register(
			"WP_CLI::add_command( 'a', \$cmd );",
			"class FolderCommand {\n\tpublic function zeta() {}\n\tpublic function alpha() {}\n}\n"
		);
		[ $rc, $out ] = CommandRunner::run(new WpCliCommandListCommand(), [ $this->dir ]);
		self::assertSame(0, $rc);
		self::assertSame("FolderCommand::alpha=alpha\nFolderCommand::zeta=zeta\n", $out);
	}

	public function testNotADirectoryAndWrongUsageGiveCodeTwo(): void
	{
		[ $rc, , $err ] = CommandRunner::run(new WpCliCommandListCommand(), [ $this->dir . '/nope' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('not a directory', $err);
		[ $rc ] = CommandRunner::run(new WpCliCommandListCommand(), []);
		self::assertSame(2, $rc);
	}

	#[Group('product-trees')]
	public function testRealProTreeRegistersCommands(): void
	{
		$lines = ( new Resolver() )->resolve(ProductTrees::pro() . '/src/Modules/Cli')['lines'];
		self::assertNotSame([], $lines, 'в src/Modules/Cli PRO не найдено ни одной подкоманды WP-CLI');
	}
}

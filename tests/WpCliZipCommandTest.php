<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\WpCliCommands\ZipCommand;

final class WpCliZipCommandTest extends TestCase
{
	private const MODULE  = "<?php\nWP_CLI::add_command( 'demo folder', new FolderCommand() );\n";
	private const CLASS_  = "<?php\nclass FolderCommand {\n\t/**\n\t * Creates a folder.\n\t *\n\t * @subcommand make-it\n\t */\n\tpublic function create() {}\n\tpublic function list_all() {}\n}\n";
	private const STRIPPED = "<?php\nclass FolderCommand {\n\tpublic function create() {}\n\tpublic function list_all() {}\n}\n";

	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-wpcli-zip-' . bin2hex(random_bytes(6));
		mkdir($this->dir . '/repo/src/Cli', 0777, true);
		file_put_contents($this->dir . '/repo/demo-plugin.php', "<?php\n/**\n * Plugin Name: Demo\n */\n");
		file_put_contents($this->dir . '/repo/src/Cli/Module.php', self::MODULE);
		file_put_contents($this->dir . '/repo/src/Cli/FolderCommand.php', self::CLASS_);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/** @param array<string,string> $files path in archive → text */
	private function zip(array $files): string
	{
		$path = $this->dir . '/demo-plugin.zip';
		$zip  = new \ZipArchive();
		self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
		foreach ($files as $name => $text) {
			$zip->addFromString($name, $text);
		}
		$zip->close();
		return $path;
	}

	public function testArchiveWithTheSameSubcommandsPasses(): void
	{
		$zip = $this->zip([ 'demo-plugin/src/Cli/Module.php' => self::MODULE, 'demo-plugin/src/Cli/FolderCommand.php' => self::CLASS_ ]);
		[ $rc, $out ] = CommandRunner::run(new ZipCommand(), [ $this->dir . '/repo', $zip ]);
		self::assertSame(0, $rc);
		self::assertStringContainsString('2 subcommand(s)', $out);
	}

	public function testDocblockLostInTheArchiveRenamesTheSubcommandAndBlocks(): void
	{
		$zip = $this->zip([ 'demo-plugin/src/Cli/Module.php' => self::MODULE, 'demo-plugin/src/Cli/FolderCommand.php' => self::STRIPPED ]);
		[ $rc, , $err ] = CommandRunner::run(new ZipCommand(), [ $this->dir . '/repo', $zip ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('  - FolderCommand::create=make-it', $err);
		self::assertStringContainsString('  + FolderCommand::create=create', $err);
	}

	public function testSourceWithoutSubcommandsCannotBeJudged(): void
	{
		file_put_contents($this->dir . '/repo/src/Cli/Module.php', "<?php\n");
		$zip = $this->zip([ 'demo-plugin/src/Cli/Module.php' => "<?php\n" ]);
		[ $rc, , $err ] = CommandRunner::run(new ZipCommand(), [ $this->dir . '/repo', $zip ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('there are no WP-CLI subcommands', $err);
	}

	public function testMissingArchiveOrSourcesUnderTheSlugOrWrongUsageGiveCodeTwo(): void
	{
		[ $rc ] = CommandRunner::run(new ZipCommand(), [ $this->dir . '/repo', $this->dir . '/none.zip' ]);
		self::assertSame(2, $rc);
		$zip = $this->zip([ 'other/src/Cli/Module.php' => self::MODULE ]);
		[ $rc, , $err ] = CommandRunner::run(new ZipCommand(), [ $this->dir . '/repo', $zip ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('the archive contains no PHP files under demo-plugin/src/', $err);
		[ $rc ] = CommandRunner::run(new ZipCommand(), [ $this->dir . '/repo' ]);
		self::assertSame(2, $rc);
	}
}

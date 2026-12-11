<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Support\CoreBin as Door;

/**
 * `Support\CoreBin` is the only door to core-bin commands: a command resolves through the package's own map
 * (`package.json` → `bin`), and nobody builds the path by hand. Here: the door refuses what the package does not declare,
 * no code of this package goes around the door, and core-bin messages name only core-bin's own commands — never a
 * package-manager alias of a product (`pnpm run build:i18n`), which core-bin does not own and which goes stale silently.
 */
final class CoreBinDoorTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-door-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/bin', 0700, true);
		file_put_contents($this->dir . '/package.json', (string) json_encode([ 'name' => 'plathix-core-bin', 'version' => '9.9.9', 'bin' => [ 'here' => './bin/here.js', 'gone' => 'bin/gone.js' ] ]));
		file_put_contents($this->dir . '/bin/here.js', '');
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	public function testADeclaredCommandResolvesToTheFileTheMapNames(): void
	{
		self::assertSame($this->dir . '/bin/here.js', Door::scriptIn($this->dir, 'here'));
	}

	public function testACommandThePackageDoesNotDeclareIsRefused(): void
	{
		file_put_contents($this->dir . '/bin/stray.js', '');
		$this->expectExceptionMessage("core-bin 9.9.9 at {$this->dir} has no command 'stray'");
		Door::scriptIn($this->dir, 'stray');
	}

	public function testADeclaredCommandWhoseFileIsMissingIsRefused(): void
	{
		$this->expectExceptionMessage("core-bin command 'gone' is declared but its file is missing");
		Door::scriptIn($this->dir, 'gone');
	}

	public function testAnExplicitCoreBinThatIsAnotherPackageIsRefusedNotSkipped(): void
	{
		file_put_contents($this->dir . '/package.json', '{"name":"something-else"}');
		$saved = getenv('CORE_BIN');
		putenv('CORE_BIN=' . $this->dir);
		try {
			$this->expectExceptionMessage('is not the plathix-core-bin package');
			Door::packageDir();
		} finally {
			putenv($saved === false ? 'CORE_BIN' : 'CORE_BIN=' . $saved);
		}
	}

	public function testNoCodeHereBuildsACoreBinCommandPathByHand(): void
	{
		$names = array_keys((array) ( json_decode((string) file_get_contents(Door::packageDir() . '/package.json'), true)['bin'] ?? [] ));
		self::assertNotSame([], $names, 'TEST BROKEN: core-bin command map is empty');
		$byName = '~/bin/(?:' . implode('|', array_map(static fn (string $n): string => preg_quote($n, '~'), $names)) . ')\.js\b~';
		$glued  = '~[\'"]/?bin/[\'"]\s*\.~';
		$door   = realpath(dirname(__DIR__) . '/src/Support/CoreBin.php');
		$bad    = [];
		foreach ([ dirname(__DIR__) . '/src', __DIR__ ] as $root) {
			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
				$path = (string) $file->getRealPath();
				if (! str_ends_with($path, '.php') || $path === $door || str_contains($path, '/fixtures/')) {
					continue;
				}
				foreach (file($path) ?: [] as $no => $line) {
					if (preg_match($byName, $line) === 1 || preg_match($glued, $line) === 1) {
						$bad[] = $path . ':' . ( $no + 1 ) . ': ' . trim($line);
					}
				}
			}
		}
		self::assertSame([], $bad, "a core-bin command path built by hand — resolve it through Support\\CoreBin::script()/scriptIn()");
	}

	public function testCoreBinMessagesNameNoPackageManagerAlias(): void
	{
		$message = '~\b(?:err|out|stderr|stdout)\.write\(|\berrors\.push\(|\bfail\(|\bthrow new \w*Error\(|\bconsole\.(?:error|log|warn)\(~';
		$alias   = '~\b(?:p?npm|yarn)\s+(?:run\b|[\w-]+:[\w:-]+)~'; // a product script: `pnpm run x`, `pnpm build:i18n`
		$bad     = [];
		$src     = Door::packageDir() . '/src';
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
			if (! str_ends_with((string) $file, '.js')) {
				continue;
			}
			foreach (file((string) $file) ?: [] as $no => $line) {
				if (preg_match($message, $line) === 1 && preg_match($alias, $line) === 1) {
					$bad[] = $file . ':' . ( $no + 1 ) . ': ' . trim($line);
				}
			}
		}
		self::assertSame([], $bad, 'a core-bin message names a package-manager command of the product — name the core-bin command itself (e.g. `build-i18n <repository root>`)');
	}
}

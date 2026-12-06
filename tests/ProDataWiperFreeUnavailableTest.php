<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * `ProDataWiper::wipe()` does not fail fatally when the Free classes are physically unavailable.
 *
 * The only honest way is a separate PHP process in which the autoloader of the `Plathix\` namespace is never
 * registered: inside one PHPUnit run this is unprovable, because `interface_exists()` is irreversible.
 * The checks repository does not attach Free itself, and `WP_PLUGIN_DIR` points at an empty directory — as on a live site
 * where the Free files are not on disk. The PRO classes load by PSR-4 straight from `src/` of the PRO tree, without the development `vendor/`
 * (it holds the mapping `Plathix\` → Free, which a release does not have and which would make the test empty).
 */
final class ProDataWiperFreeUnavailableTest extends TestCase
{
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testWipeReturnsCleanlyWhenFreeModuleInterfaceIsUnresolvable(): void
	{
		$proSrc = ProductTrees::pro() . '/src';
		spl_autoload_register(
			static function (string $class) use ($proSrc): void {
				if (str_starts_with($class, 'PlathixPro\\')) {
					$file = $proSrc . '/' . str_replace('\\', '/', substr($class, strlen('PlathixPro\\'))) . '.php';
					if (is_file($file)) {
						require $file;
					}
				}
			}
		);
		$fakePluginDir = sys_get_temp_dir() . '/plx-uninstall-free-unavailable-' . getmypid();
		mkdir($fakePluginDir, 0777, true);
		define('WP_PLUGIN_DIR', $fakePluginDir);
		// The guard writes the reason to error_log; into a file, so the record is not taken for a failure of the child process.
		$logFile = $fakePluginDir . '.log';
		ini_set('log_errors', '1');
		ini_set('error_log', $logFile);
		eval('function switch_to_blog(int $blog_id): bool { return true; } function restore_current_blog(): bool { return true; }');

		self::assertFalse(interface_exists('Plathix\\Contracts\\ModuleInterface', false), 'Free is already loaded — the test preparation is invalid');

		$threw = null;
		try {
			// The PRO class is loaded on the fly from the PRO tree; static analysis does not see it.
			$wiperClass = ProductTrees::proClass('Cleanup\ProDataWiper');
			if (! class_exists($wiperClass)) {
				self::fail('class ' . $wiperClass . ' was not found in the PRO tree');
			}
			$reflection = new \ReflectionClass($wiperClass);
			$reflection->getMethod('wipe')->invoke($reflection->newInstance(), 1);
		} catch (\Throwable $e) {
			$threw = $e;
		} finally {
			@rmdir($fakePluginDir);
		}
		$logged = is_file($logFile) ? (string) file_get_contents($logFile) : '';
		@unlink($logFile);

		self::assertFalse(interface_exists('Plathix\\Contracts\\ModuleInterface'), 'ensureFreeAutoload() found Free although WP_PLUGIN_DIR is empty');
		self::assertStringContainsString('Free is unavailable', $logged, 'the guard did not fire: the reason for skipping the wipe was not recorded');
		self::assertNull($threw, $threw instanceof \Throwable ? 'wipe() threw ' . get_class($threw) . ': ' . $threw->getMessage() : '');
	}
}

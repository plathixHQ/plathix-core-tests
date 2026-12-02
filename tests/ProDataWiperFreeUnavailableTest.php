<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * `ProDataWiper::wipe()` не ломается фатально, когда классы Free физически недоступны.
 *
 * Единственный честный способ — отдельный PHP-процесс, где загрузчик пространства имён `Plathix\` никогда не
 * регистрируется: внутри одного прогона PHPUnit это недоказуемо, потому что `interface_exists()` необратим.
 * Репозиторий проверок сам Free не подключает, а `WP_PLUGIN_DIR` указывает на пустой каталог — как на живом сайте,
 * где файлов Free нет на диске. Классы PRO грузятся по PSR-4 прямо из `src/` дерева PRO, без `vendor/` разработки
 * (в нём лежит соответствие `Plathix\` → Free, которого в поставке нет и которое сделало бы тест пустым).
 */
final class ProDataWiperFreeUnavailableTest extends TestCase
{
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[Group('product-trees')]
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
		// Страж пишет причину в error_log; в файл, чтобы запись не принималась за сбой дочернего процесса.
		$logFile = $fakePluginDir . '.log';
		ini_set('log_errors', '1');
		ini_set('error_log', $logFile);
		eval('function switch_to_blog(int $blog_id): bool { return true; } function restore_current_blog(): bool { return true; }');

		self::assertFalse(interface_exists('Plathix\\Contracts\\ModuleInterface', false), 'Free уже загружен — подготовка теста недействительна');

		$threw = null;
		try {
			// Класс PRO грузится на лету из дерева PRO, статический анализ его не видит.
			$wiperClass = ProductTrees::proClass('Cleanup\ProDataWiper');
			if (! class_exists($wiperClass)) {
				self::fail('класс ' . $wiperClass . ' не найден в дереве PRO');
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

		self::assertFalse(interface_exists('Plathix\\Contracts\\ModuleInterface'), 'ensureFreeAutoload() нашёл Free, хотя WP_PLUGIN_DIR пуст');
		self::assertStringContainsString('Free is unavailable', $logged, 'страж не сработал: причина пропуска очистки не записана');
		self::assertNull($threw, $threw instanceof \Throwable ? 'wipe() бросил ' . get_class($threw) . ': ' . $threw->getMessage() : '');
	}
}

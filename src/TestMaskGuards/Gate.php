<?php

declare(strict_types=1);

namespace Plathix\DevBin\TestMaskGuards;

use Plathix\DevBin\Support\PluginContext;
use Plathix\DevBin\Support\TreeFiles;

/**
 * Новые объявления WP-функций и классов в тестах через собственный `function_exists()` / `class_exists()`-guard
 * запрещены: порядок обнаружения тестов PHPUnit решает, чья копия «победит», и случайная победа маскирует
 * отсутствие канонического стаба. Уже существующие файлы с guard лежат в baseline репозитория
 * (`bin/test-mask-guard-baseline.txt`) — долг записан явно и сам не растёт.
 *
 * Постоянные исключения — не долг: общие стабы и фикстуры, которым централизация невозможна по построению
 * (две несовместимые версии одного глобального символа, разный путь файла объявления, граница пространства имён).
 * Список исключений у каждой редакции свой и записан данными ниже — одним классом на обе редакции.
 */
final class Gate
{
	public const GUARD_PATTERN = '/^\s*if\s*\(\s*!\s*(function_exists|class_exists)\s*\(/';

	/** @var array<string,list<string>> слаг плагина → пути тестов относительно корня, где guard допустим постоянно */
	public const ALLOWLIST = [
		'plathix'     => [
			'tests/stubs.php', 'tests/bootstrap.php', 'tests/CoreWpFunctionStubs.php', 'tests/ListScreenSharedWpStubs.php',
			'tests/CoreTestState.php', 'tests/fixtures/action-scheduler-hookgroup-collision-stubs.php',
			'tests/fixtures/action-scheduler-recording-stubs.php', 'tests/fixtures/action-scheduler-store-mock.php',
			'tests/fixtures/svg-engine-foreign/engine-stub.php', 'tests/fixtures/svg-engine-own/engine-stub.php',
			'tests/FolderResetServiceTest.php', 'tests/FolderTrashServiceTest.php', 'tests/FolderTreeServiceTest.php',
			'tests/TrashCleanupFoldersTest.php', 'tests/RestControllerGetFoldersTest.php',
			'tests/RestControllerApiExpansionTest.php', 'tests/MediaTrashTest.php',
			'tests/ImportAjaxHandlerBehaviouralTest.php', 'tests/AttachmentEditContextTest.php',
			'tests/AttachmentMetaApiTest.php', 'tests/AttachmentMetaModuleTest.php', 'tests/PresetModuleTwoPhaseTest.php',
			'tests/PresetValidateRestTest.php', 'tests/SystemInfoProviderTest.php',
		],
		'plathix-pro' => [
			'tests/stubs.php', 'tests/bootstrap.php', 'tests/CfbVersionGuardNoticeTest.php',
			'tests/fixtures/zip-command-cli-stubs.php', 'tests/fixtures/action-scheduler-store-mock.php',
			'tests/AttachmentMetaModuleTest.php', 'tests/ListScreenProControllerBoundaryTest.php',
			'tests/ZipDownloadControllerTest.php', 'tests/ZipJobRunnerRunTest.php', 'tests/ZipRequestHandlerBehaviouralTest.php',
			'tests/ZipRequestHandlerTest.php', 'tests/ZipTreeCollectorTest.php', 'tests/DocumentsPresetTest.php',
			'tests/ShortcodeEditControllerTest.php',
		],
	];

	/**
	 * @return array<string,list<string>> файл → строки «номер:текст» с новым guard
	 * @throws \RuntimeException слаг не известен гейту или файл не читается
	 */
	public function scan(PluginContext $ctx): array
	{
		$allowed = self::ALLOWLIST[ $ctx->slug ] ?? null;
		if ($allowed === null) {
			throw new \RuntimeException('у гейта нет списка исключений для плагина ' . $ctx->slug);
		}
		$baseline = [];
		$file     = $ctx->root . '/bin/test-mask-guard-baseline.txt';
		if (is_file($file)) {
			foreach (explode("\n", (string) file_get_contents($file)) as $line) {
				if ($line !== '') {
					$baseline[ $line ] = true;
				}
			}
		}
		$found = [];
		foreach (TreeFiles::list($ctx->root, [ 'tests' ], [], '.php') as $rel) {
			if (in_array($rel, $allowed, true) || isset($baseline[ $rel ])) {
				continue;
			}
			$text = @file_get_contents($ctx->root . '/' . $rel);
			if ($text === false) {
				throw new \RuntimeException('не прочитать ' . $rel);
			}
			foreach (explode("\n", $text) as $i => $line) {
				if (preg_match(self::GUARD_PATTERN, $line) === 1) {
					$found[ $rel ][] = ( $i + 1 ) . ':' . $line;
				}
			}
		}
		return $found;
	}
}

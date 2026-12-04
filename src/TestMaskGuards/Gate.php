<?php

declare(strict_types=1);

namespace Plathix\DevBin\TestMaskGuards;

use Plathix\DevBin\Support\PluginContext;
use Plathix\DevBin\Support\TreeFiles;

/**
 * New declarations of WP functions and classes in tests through their own `function_exists()` / `class_exists()`-guard
 * are forbidden: PHPUnit's test discovery order decides whose copy «wins», and an accidental win masks the
 * absence of a canonical stub. Existing files with a guard are listed in the repository baseline
 * (`bin/test-mask-guard-baseline.txt`) — the debt is recorded explicitly and does not grow on its own.
 *
 * Permanent exceptions are not debt: shared stubs and fixtures that cannot be centralized by design
 * (two incompatible versions of the same global symbol, different declaration file paths, namespace boundaries).
 * Each edition has its own exception list, recorded in the data below — one class for both editions.
 */
final class Gate
{
	public const GUARD_PATTERN = '/^\s*if\s*\(\s*!\s*(function_exists|class_exists)\s*\(/';

	/** @var array<string,list<string>> plugin slug → test paths relative to the root where a guard is permanently allowed */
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
	 * @return array<string,list<string>> file → «number:text» lines with a new guard
	 * @throws \RuntimeException slug is unknown to the gate or the file cannot be read
	 */
	public function scan(PluginContext $ctx): array
	{
		$allowed = self::ALLOWLIST[ $ctx->slug ] ?? null;
		if ($allowed === null) {
			throw new \RuntimeException('the gate has no exception list for plugin ' . $ctx->slug);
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
				throw new \RuntimeException('cannot read ' . $rel);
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

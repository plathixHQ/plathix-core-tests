<?php

declare(strict_types=1);

namespace Plathix\DevBin\I18nCatalog;

use Plathix\DevBin\I18nCompleteness\Command as CompletenessCommand;
use Plathix\DevBin\Support\CoreBin;
use Plathix\DevBin\Support\PluginContext;
use Plathix\DevBin\Support\Process;

/**
 * A safety net, not a mechanism: the translation catalog of the repository matches what the generator writes, and is complete.
 *   1. the catalog is exactly what the generator writes (`build-i18n <root> --check` of core-bin): an added or removed string
 *      without regeneration, a hand edit, an extra derived file under `languages/`;
 *   2. every code string has a translation, except the accepted debt in `bin/i18n-baseline-<slug>.txt`.
 * The generator is a script of the `core-bin` package (the build is JS on node), called as an external program; the completeness check is a command of this repository (`I18nCompleteness\Command`). There are no second copies of the rules.
 */
final class SyncCheck
{
	/**
	 * @return list<string> failures; empty means the catalog matches the generator and is complete
	 * @throws \RuntimeException no config or the temporary directory was not created
	 */
	public function check(string $root): array
	{
		$root = rtrim($root, '/');
		$ctx  = PluginContext::detect($root);
		$cfg  = Config::load($root);
		$run  = Process::run([ 'node', CoreBin::script('build-i18n', $root), $root, '--check' ], $root);
		if ($run['code'] !== 0) {
			return [ 'the translation catalog is not in sync with the code: ' . trim($run['output']) ];
		}
		$out = sys_get_temp_dir() . '/plx-i18n-out-' . bin2hex(random_bytes(5));
		mkdir($out, 0777, true);
		try {
			$gen = Process::run([ 'node', CoreBin::script('build-i18n', $root), $root, '--out=' . $out ], $root);
			if ($gen['code'] !== 0) {
				return [ 'build-i18n --out failed: ' . trim($gen['output']) ];
			}
			$baseline = 'bin/i18n-baseline-' . $ctx->slug . '.txt';
			$failures = [];
			foreach ($cfg->locales as $locale) {
				if ($this->completenessCode($out . '/' . $cfg->textDomain . '-' . $locale . '.po', $root . '/' . $baseline) !== 0) {
					$failures[] = $cfg->textDomain . '-' . $locale . ': untranslated strings beyond ' . $baseline . '.';
				}
			}
			return $failures;
		} finally {
			array_map('unlink', glob($out . '/*') ?: []);
			rmdir($out);
		}
	}

	private function completenessCode(string $po, string $baseline): int
	{
		$sink = fopen('php://memory', 'w+');
		if ($sink === false) {
			throw new \RuntimeException('could not open a temporary stream');
		}
		$code = ( new CompletenessCommand() )->run([ $po, $baseline ], $sink, $sink);
		fclose($sink);
		return $code;
	}
}

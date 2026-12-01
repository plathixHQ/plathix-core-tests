<?php

declare(strict_types=1);

namespace Plathix\DevBin\I18nCatalog;

use Plathix\DevBin\I18nCompleteness\Command as CompletenessCommand;
use Plathix\DevBin\Support\CoreBin;
use Plathix\DevBin\Support\PluginContext;
use Plathix\DevBin\Support\Process;

/**
 * Страховочная сетка, не механизм: каталог переводов репозитория совпадает с тем, что пишет генератор, и полон
 *   1. каталог ровно такой, какой пишет генератор (`bin/build-i18n.sh --check`): добавленная или удалённая строка
 *      без перегенерации, правка руками, лишний производный файл под `languages/`;
 *   2. у каждой строки кода есть перевод, кроме принятого долга в `bin/i18n-baseline-<слаг>.txt`.
 * Генератор — скрипт пакета `core-bin` (сборка — JS на node), вызывается как внешняя программа; проверка полноты — команда этого репозитория (`I18nCompleteness\Command`). Вторых копий правил нет.
 */
final class SyncCheck
{
	/**
	 * @return list<string> провалы; пусто — каталог совпадает с генератором и полон
	 * @throws \RuntimeException нет конфига или временный каталог не создан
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
				return [ 'build-i18n --out не выполнен: ' . trim($gen['output']) ];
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
			throw new \RuntimeException('не удалось открыть временный поток');
		}
		$code = ( new CompletenessCommand() )->run([ $po, $baseline ], $sink, $sink);
		fclose($sink);
		return $code;
	}
}

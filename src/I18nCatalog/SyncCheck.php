<?php

declare(strict_types=1);

namespace Plathix\DevBin\I18nCatalog;

use Plathix\DevBin\I18nBuild\Command as BuildCommand;
use Plathix\DevBin\I18nCompleteness\Command as CompletenessCommand;
use Plathix\DevBin\Support\PluginContext;
use Plathix\DevBin\Support\Process;

/**
 * Страховочная сетка, не механизм: каталог переводов репозитория совпадает с тем, что пишет генератор, и полон
 *   1. каталог ровно такой, какой пишет генератор (`bin/build-i18n.sh --check`): добавленная или удалённая строка
 *      без перегенерации, правка руками, лишний производный файл под `languages/`;
 *   2. у каждой строки кода есть перевод, кроме принятого долга в `bin/i18n-baseline-<слаг>.txt`.
 * Генератор (`I18nBuild\Command`) и проверка полноты (`I18nCompleteness\Command`) — команды этого же репозитория, вызываются без оболочки; вторых копий правил нет.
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
		$run  = $this->generator([ $root, '--check' ]);
		if ($run['code'] !== 0) {
			return [ 'the translation catalog is not in sync with the code: ' . trim($run['output']) ];
		}
		$out = sys_get_temp_dir() . '/plx-i18n-out-' . bin2hex(random_bytes(5));
		mkdir($out, 0777, true);
		try {
			$gen = $this->generator([ $root, '--out=' . $out ]);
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

	/**
	 * @param list<string> $args
	 * @return array{code:int,output:string} код и объединённый вывод генератора
	 */
	private function generator(array $args): array
	{
		$sink = fopen('php://memory', 'w+');
		if ($sink === false) {
			throw new \RuntimeException('не удалось открыть временный поток');
		}
		$code = ( new BuildCommand() )->run($args, $sink, $sink);
		rewind($sink);
		$output = (string) stream_get_contents($sink);
		fclose($sink);
		return [ 'code' => $code, 'output' => $output ];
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

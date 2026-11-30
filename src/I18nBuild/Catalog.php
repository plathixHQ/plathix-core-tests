<?php

declare(strict_types=1);

namespace Plathix\DevBin\I18nBuild;

use Plathix\DevBin\Support\Process;

/**
 * Каталог переводов `.po` через утилиты gettext: слияние с шаблоном `.pot` и канонический вид файла.
 * Утилиты внешние (msgmerge, msgattrib); правила канона — здесь, один раз.
 */
final class Catalog
{
	/** @return list<string> имена недостающих утилит gettext */
	public static function missingTools(): array
	{
		return array_values(array_filter([ 'msgattrib', 'msgmerge', 'msgcat' ], static fn (string $tool): bool => Process::which($tool) === null));
	}

	/**
	 * Шаблон: дата создания обнуляется, иначе каждый запуск меняет файл.
	 */
	public static function normalizePot(string $pot): void
	{
		$text = (string) file_get_contents($pot);
		file_put_contents($pot, preg_replace('/^"POT-Creation-Date:[^\\\\\n]*\\\\n"$/m', '"POT-Creation-Date: \\\\n"', $text));
	}

	/**
	 * Каталог, слитый с шаблоном: новые строки добавлены пустыми, исчезнувшие из кода удалены, нечёткого подбора нет.
	 *
	 * @throws \RuntimeException утилита не справилась
	 */
	public static function merge(string $catalog, string $pot, string $out): void
	{
		$tmp = tempnam(sys_get_temp_dir(), 'plx-merge');
		try {
			$merge = Process::run([ 'msgmerge', '--no-fuzzy-matching', '--no-wrap', '--quiet', $catalog, $pot, '-o', (string) $tmp ]);
			if ($merge['code'] !== 0) {
				throw new \RuntimeException("i18n_catalog_merge: msgmerge failed for {$catalog}");
			}
			$attrib = Process::run([ 'msgattrib', '--no-obsolete', '--no-wrap', (string) $tmp, '-o', $out ]);
			if ($attrib['code'] !== 0) {
				throw new \RuntimeException("i18n_catalog_merge: msgattrib failed for {$catalog}");
			}
		} finally {
			@unlink((string) $tmp);
		}
	}

	/**
	 * Канонический вид: без устаревших записей, ссылок на места и переносов, записи отсортированы; из комментариев
	 * остаётся только флаг `fuzzy`; даты создания и правки обнулены.
	 *
	 * @throws \RuntimeException msgattrib не разобрал файл
	 */
	public static function canonicalize(string $in, string $out): void
	{
		$tmp = tempnam(sys_get_temp_dir(), 'plx-canon');
		try {
			$run = Process::run([ 'msgattrib', '--no-obsolete', '--no-location', '--no-wrap', '--sort-output', $in, '-o', (string) $tmp ]);
			if ($run['code'] !== 0) {
				throw new \RuntimeException("i18n_catalog_canonicalize: msgattrib could not parse {$in}");
			}
			$lines = [];
			foreach (explode("\n", (string) file_get_contents((string) $tmp)) as $line) {
				if (str_starts_with($line, '#.') || str_starts_with($line, '#|')) {
					continue;
				}
				if (str_starts_with($line, '#,')) {
					$flags = array_map('trim', explode(',', substr($line, 2)));
					if (in_array('fuzzy', $flags, true)) {
						$lines[] = '#, fuzzy';
					}
					continue;
				}
				$lines[] = preg_replace('/^"(POT-Creation-Date|PO-Revision-Date):[^\\\\]*\\\\n"$/', '"$1: \\\\n"', $line);
			}
			file_put_contents($out, implode("\n", $lines));
		} finally {
			@unlink((string) $tmp);
		}
	}
}

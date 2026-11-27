<?php

declare(strict_types=1);

namespace Plathix\DevBin\SuppressionJustification;

/**
 * Каждое новое подавление phpcs в добавленных строках diff несёт причину после ` -- `. Матчится директива,
 * а не строка: хвост обрезается по `?>` и конец блочного комментария после позиции директивы, и сканируется каждое вхождение.
 * Устаревшие `@codingStandardsIgnore*` поля причины не имеют — форма запрещена безусловно.
 */
final class Gate
{
	/** Добавленная строка похожа на комментарий с директивой подавления. */
	public const LINE_PATTERN = '/(\/\/|#|\/\*|\*)[ \t\r\n\f\v]*(@?phpcs:(ignore|disable)|@codingStandardsIgnore)/';

	public const LEGACY_PATTERN = '/^@codingStandardsIgnore(File|Start|End|Line)\b/i';

	public const ENABLE_PATTERN = '/^@?phpcs:enable\b/i';

	public const DIRECTIVE_PATTERN = '/^@?phpcs:(ignorefile|ignore|disable)(\s|$)/i';

	public const JUSTIFIED_PATTERN = '/^@?phpcs:(ignorefile|ignore|disable)(\s+[A-Za-z0-9_.,]+(\s*,\s*[A-Za-z0-9_.,]+)*)?\s+--\s+\S/i';

	/**
	 * @param  string $diff объединённый unified diff с `-U0`
	 * @return array{suppressions:list<string>,legacy:list<string>} строки «файл: текст» без обоснования
	 */
	public function check(string $diff): array
	{
		$suppressions = [];
		$legacy       = [];
		foreach ($this->addedLines($diff) as [ $file, $line ]) {
			if (preg_match(self::LINE_PATTERN, $line) !== 1) {
				continue;
			}
			$added = (string) preg_replace([ '/^\+/', '/\?>.*$/', '#\*/.*$#' ], '', $line);
			$shown = (string) preg_replace('/^\+\s*/', '', $line);
			foreach (explode("\n", (string) preg_replace('/(@?phpcs:|@codingStandardsIgnore)/', "\n$1", $added)) as $fragment) {
				if ($fragment === '') {
					continue;
				}
				if (preg_match(self::LEGACY_PATTERN, $fragment) === 1) {
					$legacy[] = $file . ' (legacy-директива запрещена, замени на phpcs:ignore): ' . $shown;
					continue;
				}
				if (preg_match(self::ENABLE_PATTERN, $fragment) === 1) {
					continue;
				}
				if (preg_match(self::DIRECTIVE_PATTERN, $fragment) === 1 && preg_match(self::JUSTIFIED_PATTERN, $fragment) !== 1) {
					$suppressions[] = $file . ': ' . $shown;
				}
			}
		}
		return [ 'suppressions' => $suppressions, 'legacy' => $legacy ];
	}

	/**
	 * @return list<array{0:string,1:string}> файл `.php` и добавленная строка вместе с плюсом
	 */
	private function addedLines(string $diff): array
	{
		$rows = [];
		$file = null;
		foreach (explode("\n", $diff) as $line) {
			if (str_starts_with($line, '+++ ')) {
				$path = substr($line, 4);
				$file = str_starts_with($path, 'b/') && str_ends_with($path, '.php') ? substr($path, 2) : null;
				continue;
			}
			if ($file !== null && str_starts_with($line, '+')) {
				$rows[] = [ $file, $line ];
			}
		}
		return $rows;
	}
}

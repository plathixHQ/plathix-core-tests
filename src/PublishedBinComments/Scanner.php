<?php

declare(strict_types=1);

namespace Plathix\DevBin\PublishedBinComments;

use Plathix\DevBin\Support\PyText;

/**
 * Комментарии общих `bin/*`, уходящих в публичный репозиторий Free (массив `BIN_WHITELIST` скрипта публикации),
 * не называют PRO по имени. Правило — {@see ProNameRule}, лексер — {@see CommentLexer}.
 */
final class Scanner
{
	public function __construct(
		private readonly ProNameRule $rule,
		private readonly CommentLexer $lexer = new CommentLexer(),
	) {
	}

	/**
	 * Имена файлов из массива `BIN_WHITELIST` скрипта публикации.
	 *
	 * @return list<string>
	 * @throws \RuntimeException нет скрипта, нет массива или он пуст
	 */
	public function publishedList(string $script): array
	{
		$text = @file_get_contents($script);
		if ($text === false) {
			throw new \RuntimeException('нет скрипта публикации ' . $script);
		}
		if (preg_match('/^BIN_WHITELIST=\(\s*\n(.*?)^\)/ms', $text, $m) !== 1) {
			throw new \RuntimeException('в ' . $script . ' нет массива BIN_WHITELIST');
		}
		$names = [];
		foreach (explode("\n", $m[1]) as $row) {
			$row = trim($row);
			if ($row !== '' && ! str_starts_with($row, '#')) {
				$names[] = $row;
			}
		}
		if ($names === []) {
			throw new \RuntimeException('массив BIN_WHITELIST в ' . $script . ' пуст');
		}
		return $names;
	}

	/**
	 * @param  list<string> $dirs каталоги `bin`, файл ищется по порядку
	 * @return list<string> строки «имя:строка: текст»
	 * @throws \RuntimeException проверку честно не выполнить
	 */
	public function scan(string $script, array $dirs): array
	{
		$violations = [];
		foreach ($this->publishedList($script) as $name) {
			$style = CommentLexer::EXT_STYLE[ pathinfo($name, PATHINFO_EXTENSION) ] ?? null;
			if ($style === null) {
				continue;
			}
			$path = null;
			foreach ($dirs as $dir) {
				if (is_file(PyText::joinPath($dir, $name))) {
					$path = PyText::joinPath($dir, $name);
					break;
				}
			}
			if ($path === null) {
				throw new \RuntimeException('файл ' . $name . ' из BIN_WHITELIST не найден в ' . implode(', ', $dirs));
			}
			$src = @file_get_contents($path);
			if ($src === false || ! mb_check_encoding($src, 'UTF-8')) {
				throw new \RuntimeException('не прочитать ' . $path);
			}
			foreach ($this->lexer->comments($src, $style) as [ $first, $text ]) {
				foreach (explode("\n", $text) as $k => $raw) {
					if ($this->rule->violates($raw)) {
						$violations[] = $name . ':' . ( $first + $k ) . ': ' . PyText::head(PyText::strip($raw), 160);
					}
				}
			}
		}
		return $violations;
	}
}

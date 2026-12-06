<?php

declare(strict_types=1);

namespace Plathix\DevBin\PublishedBinComments;

use Plathix\DevBin\Support\PyText;

/**
 * Comments of the shared `bin/*` that go to the public Free repository (the `BIN_WHITELIST` array of the publication script)
 * do not name PRO by name. The rule is {@see ProNameRule}, the lexer is {@see CommentLexer}.
 */
final class Scanner
{
	public function __construct(
		private readonly ProNameRule $rule,
		private readonly CommentLexer $lexer = new CommentLexer(),
	) {
	}

	/**
	 * File names from the `BIN_WHITELIST` array of the publication script.
	 *
	 * @return list<string>
	 * @throws \RuntimeException no script, no array, or it is empty
	 */
	public function publishedList(string $script): array
	{
		$text = @file_get_contents($script);
		if ($text === false) {
			throw new \RuntimeException('no publication script ' . $script);
		}
		if (preg_match('/^BIN_WHITELIST=\(\s*\n(.*?)^\)/ms', $text, $m) !== 1) {
			throw new \RuntimeException($script . ' has no BIN_WHITELIST array');
		}
		$names = [];
		foreach (explode("\n", $m[1]) as $row) {
			$row = trim($row);
			if ($row !== '' && ! str_starts_with($row, '#')) {
				$names[] = $row;
			}
		}
		if ($names === []) {
			throw new \RuntimeException('the BIN_WHITELIST array in ' . $script . ' is empty');
		}
		return $names;
	}

	/**
	 * @param  list<string> $dirs `bin` directories, the file is looked up in order
	 * @return list<string> "name:line: text" lines
	 * @throws \RuntimeException the check cannot honestly be done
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
				throw new \RuntimeException('file ' . $name . ' from BIN_WHITELIST was not found in ' . implode(', ', $dirs));
			}
			$src = @file_get_contents($path);
			if ($src === false || ! mb_check_encoding($src, 'UTF-8')) {
				throw new \RuntimeException('cannot read ' . $path);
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

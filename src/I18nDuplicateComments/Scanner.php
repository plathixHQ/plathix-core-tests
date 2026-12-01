<?php

declare(strict_types=1);

namespace Plathix\DevBin\I18nDuplicateComments;

use Plathix\DevBin\Support\TreeFiles;

/**
 * `wp i18n make-pot` оставляет на итоговый msgid ровно один блочный комментарий переводчика (с меткой translators), даже когда
 * несколько мест вызова с одним msgid написали разный текст; остальные молча теряются из `.pot`.
 * Сканер намеренно узкий, не разбор грамматики gettext: один блочный комментарий `translators:` непосредственно
 * перед вызовом `__()`, `_e()`, `esc_html__()`, `esc_html_e()`, `esc_attr__()`, `esc_attr_e()`, `_n()`.
 * msgctxt, многострочные вызовы и множественное число как отдельный ключ не поддерживаются.
 */
final class Scanner
{
	/** Что считается вызовом gettext для этого сканера (единственное описание). */
	public const CALL_PATTERN = '/(^|[^A-Za-z0-9_])(__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e|_n)\s*\(/';

	public const COMMENT_PATTERN = '/^\/\*\s*translators:/';

	public const MSGID_PATTERN = "/\\(\\s*'[^']*'/";

	/**
	 * @param  list<string> $roots каталоги исходников
	 * @return array<string,list<array{file:string,line:int,comment:string}>> msgid → записи групп, где комментарии различаются
	 * @throws \RuntimeException корень не каталог или файл не читается
	 */
	public function conflicts(array $roots): array
	{
		foreach ($roots as $root) {
			if (! is_dir($root)) {
				throw new \RuntimeException('source root not found: ' . $root);
			}
		}
		$groups = [];
		foreach ($this->files($roots) as $file) {
			$text = @file_get_contents($file);
			if ($text === false) {
				throw new \RuntimeException('не прочитать ' . $file);
			}
			$comment = '';
			foreach (explode("\n", $text) as $i => $line) {
				$trimmed = ltrim($line);
				if (preg_match(self::COMMENT_PATTERN, $trimmed) === 1) {
					$comment = $trimmed;
					continue;
				}
				if ($trimmed === '') {
					continue;
				}
				if ($comment !== '' && preg_match(self::CALL_PATTERN, $trimmed) === 1 && preg_match(self::MSGID_PATTERN, $line, $m) === 1) {
					$groups[ $m[0] ][] = [ 'file' => $file, 'line' => $i + 1, 'comment' => $comment ];
				}
				$comment = '';
			}
		}
		ksort($groups, SORT_STRING);
		return array_filter($groups, static fn (array $rows): bool => count(array_unique(array_column($rows, 'comment'))) > 1);
	}

	/**
	 * @param  list<string> $roots
	 * @return list<string>
	 */
	private function files(array $roots): array
	{
		$out = [];
		foreach ($roots as $root) {
			foreach (TreeFiles::list($root, [ '.' ]) as $rel) {
				$rel = substr($rel, 2);
				if (! preg_match('/\.(php|js)$/', $rel) || preg_match('#(__tests__/|\.test\.js$|\.spec\.js$)#', $root . '/' . $rel) === 1) {
					continue;
				}
				$out[] = rtrim($root, '/') . '/' . $rel;
			}
		}
		$out = array_values(array_unique($out));
		sort($out, SORT_STRING);
		return $out;
	}
}

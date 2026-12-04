<?php

declare(strict_types=1);

namespace Plathix\DevBin\I18nDuplicateComments;

use Plathix\DevBin\Support\TreeFiles;

/**
 * `wp i18n make-pot` leaves exactly one translator block comment (with the translators label) for the resulting msgid, even when
 * multiple call sites with the same msgid contain different text; the others are silently lost from the `.pot`.
 * The scanner is intentionally narrow, not a parser for gettext grammar: one `translators:` block comment immediately
 * before a call to `__()`, `_e()`, `esc_html__()`, `esc_html_e()`, `esc_attr__()`, `esc_attr_e()`, `_n()`.
 * msgctxt, multiline calls, and plural forms as a separate key are not supported.
 */
final class Scanner
{
	/** What counts as a gettext call for this scanner (the sole definition). */
	public const CALL_PATTERN = '/(^|[^A-Za-z0-9_])(__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e|_n)\s*\(/';

	public const COMMENT_PATTERN = '/^\/\*\s*translators:/';

	public const MSGID_PATTERN = "/\\(\\s*'[^']*'/";

	/**
	 * @param  list<string> $roots source directories
	 * @return array<string,list<array{file:string,line:int,comment:string}>> msgid → group entries where comments differ
	 * @throws \RuntimeException root is not a directory or a file cannot be read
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
				throw new \RuntimeException('cannot read ' . $file);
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

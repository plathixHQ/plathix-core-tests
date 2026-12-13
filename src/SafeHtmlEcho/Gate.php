<?php

declare(strict_types=1);

namespace Plathix\DevBin\SafeHtmlEcho;

use Plathix\DevBin\Support\TreeFiles;

/**
 * The result of `wp_kses()` / `wp_kses_post()` reaches output only through `SafeHtml`.
 *
 * Axis 1 — a direct `echo wp_kses(...)`, including a call spanning multiple lines.
 * Axis 2 — a function returning the result of `wp_kses()` and declared as `: string`; the window checks five
 * lines before `return`. A one-line signature with `return` on the same line is not caught by the window — this is a known
 * limitation of the check, not a silent hole.
 * Excluded: the root `tests/` directory and `<directory>/SafeHtml.php` files one level below the root.
 */
final class Gate
{
	public const ECHO_PATTERN = '/echo\s+wp_kses(_post)?\s*\(/';

	public const RETURN_PATTERN = '/return wp_kses(_post)?\(/';

	public const SIGNATURE_PATTERN = '/:\s*string\s*\{/';

	/** Number of context lines before `return`. */
	public const WINDOW = 5;

	/**
	 * @return array{echo:list<string>,returns:list<string>} findings in the form “path:line:text” by axis
	 * @throws \RuntimeException root is not a directory or a file cannot be read
	 */
	public function scan(string $root): array
	{
		if (! is_dir($root)) {
			throw new \RuntimeException('not a directory: ' . $root);
		}
		$echo    = [];
		$returns = [];
		foreach ($this->files($root) as $rel) {
			if (! preg_match('/\.(php|phtml)$/', $rel) || preg_match('#^[^/]+/SafeHtml\.php$#', $rel) === 1) {
				continue;
			}
			$text = @file_get_contents($root . '/' . $rel);
			if ($text === false) {
				throw new \RuntimeException('unable to read ' . $rel);
			}
			$lines = explode("\n", $text);
			if (preg_match_all(self::ECHO_PATTERN, $text, $m, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($m[0] as [ , $offset ]) {
					$n      = substr_count($text, "\n", 0, (int) $offset);
					$echo[] = $rel . ':' . ( $n + 1 ) . ':' . $lines[ $n ];
				}
			}
			foreach ($lines as $i => $line) {
				if (preg_match(self::RETURN_PATTERN, $line) !== 1) {
					continue;
				}
				for ($k = max(0, $i - self::WINDOW); $k <= $i; ++$k) {
					if (preg_match(self::SIGNATURE_PATTERN, $lines[ $k ]) === 1) {
						$returns[] = $rel . ':' . ( $i + 1 ) . ':' . $line;
						break;
					}
				}
			}
		}
		return [ 'echo' => $echo, 'returns' => $returns ];
	}

	/**
	 * @return list<string> the repository's files ({@see TreeFiles::tracked()}) outside `tests/` and hidden paths — an installation
	 *         next to the sources is not tracked, so it is never scanned
	 */
	private function files(string $root): array
	{
		return array_values(array_filter(
			TreeFiles::tracked($root),
			static fn (string $rel): bool => ! str_starts_with($rel, 'tests/') && ! preg_match('#(^|/)\.#', $rel) && is_file($root . '/' . $rel)
		));
	}
}

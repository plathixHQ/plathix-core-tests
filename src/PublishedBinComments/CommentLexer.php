<?php

declare(strict_types=1);

namespace Plathix\DevBin\PublishedBinComments;

/**
 * Extracts comments from shell, python, js or php source: `#`, `//`, block comments with an asterisk; quoted strings
 * are skipped whole. Limit: the body of a heredoc is read as code.
 */
final class CommentLexer
{
	public const STYLE_HASH = 'hash';

	public const STYLE_C = 'c';

	public const STYLE_CPHP = 'cphp';

	/** File extension → comment style; extensions outside the list are not checked. */
	public const EXT_STYLE = [
		'sh'  => self::STYLE_HASH,
		'py'  => self::STYLE_HASH,
		'js'  => self::STYLE_C,
		'mjs' => self::STYLE_C,
		'php' => self::STYLE_CPHP,
	];

	/**
	 * @return list<array{0:int,1:string}> the number of the first line and the text of the comment
	 */
	public function comments(string $src, string $style): array
	{
		$out  = [];
		$i    = 0;
		$line = 1;
		$n    = strlen($src);
		$cLike = $style === self::STYLE_C || $style === self::STYLE_CPHP;
		while ($i < $n) {
			$c  = $src[ $i ];
			$nx = $i + 1 < $n ? $src[ $i + 1 ] : '';
			if ($c === "\n") {
				++$line;
				++$i;
				continue;
			}
			if ($cLike && $c === '/' && $nx === '/') {
				$j     = strpos($src, "\n", $i);
				$j     = $j === false ? $n : $j;
				$out[] = [ $line, substr($src, $i, $j - $i) ];
				$i     = $j;
				continue;
			}
			if ($cLike && $c === '/' && $nx === '*') {
				$j     = strpos($src, '*/', $i + 2);
				$j     = $j === false ? $n : $j + 2;
				$out[] = [ $line, substr($src, $i, $j - $i) ];
				$line += substr_count($src, "\n", $i, $j - $i);
				$i     = $j;
				continue;
			}
			if ($c === '"' || $c === "'" || $c === '`') {
				$j = $i + 1;
				while ($j < $n) {
					if ($src[ $j ] === '\\') {
						$j += 2;
						continue;
					}
					if ($src[ $j ] === $c || ( $src[ $j ] === "\n" && $c !== '`' )) {
						break;
					}
					++$j;
				}
				$line += substr_count($src, "\n", $i, min($j, $n) - $i);
				$i     = $j + 1;
				continue;
			}
			$hash = $style === self::STYLE_HASH || $style === self::STYLE_CPHP;
			if (
				$c === '#' && $hash
				&& ( $i === 0 || strpos(" \t;\n", $src[ $i - 1 ]) !== false )
				&& ! ( $line === 1 && $nx === '!' )
			) {
				$j     = strpos($src, "\n", $i);
				$j     = $j === false ? $n : $j;
				$out[] = [ $line, substr($src, $i, $j - $i) ];
				$i     = $j;
				continue;
			}
			++$i;
		}
		return $out;
	}
}

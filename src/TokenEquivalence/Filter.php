<?php

declare(strict_types=1);

namespace Plathix\DevBin\TokenEquivalence;

/**
 * «Что не должно меняться при вырезании комментариев»: поток значимых токенов PHP, HTML без комментариев и токены
 * JS-зон (скрипты внутри HTML и буферов `ob_start()`), CSS без комментариев. Два текста «одинаковы по токенам», если
 * строки, которые возвращают эти функции, равны.
 */
final class Filter
{
	/** Токены PHP, HTML и JS-зон одного PHP-файла в одной строке. Без лексера JS (Peast) зоны не разбираются. */
	public static function php(string $src, bool $jsLexer): string
	{
		$code       = [];
		$html       = '';
		$jsZones    = [];
		$bufferOpen = false;
		$sig        = [];
		foreach (token_get_all($src) as $t) {
			if (is_array($t)) {
				if ($t[0] === T_CLOSE_TAG && implode('', array_slice($sig, -4)) === 'ob_start();') {
					$bufferOpen = true;
				}
				if ($t[0] === T_STRING && preg_match('/^ob_(get_clean|get_contents|end_clean|end_flush|get_flush)$/', $t[1]) === 1) {
					$bufferOpen = false;
				}
				if (! in_array($t[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_CLOSE_TAG, T_OPEN_TAG, T_INLINE_HTML ], true)) {
					$sig[] = $t[1];
					if (count($sig) > 4) {
						array_shift($sig);
					}
				}
				if (in_array($t[0], [ T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_OPEN_TAG, T_CLOSE_TAG ], true)) {
					continue;
				}
				if ($t[0] === T_INLINE_HTML) {
					$h          = $t[1];
					$isJsBuffer = $bufferOpen && trim($h) !== '' && ltrim($h)[0] !== '<';
					$bufferOpen = false;
					$clean      = (string) preg_replace('/<!--(?!\[if|<!\[endif).*?-->/s', '', $h);
					if ($isJsBuffer) {
						$jsZones[] = $clean;
						$clean     = 'ZONEMARKER';
					} elseif (preg_match_all('#<script\b[^>]*>(.*?)</script>#is', $clean, $sm, PREG_OFFSET_CAPTURE) > 0) {
						foreach (array_reverse($sm[1]) as $hit) {
							$jsZones[] = $hit[0];
							$clean     = substr_replace($clean, 'ZONEMARKER', $hit[1], strlen($hit[0]));
						}
					}
					$html .= $clean;
					continue;
				}
				$code[] = $t[0] . ':' . $t[1];
			} else {
				$sig[] = $t;
				if (count($sig) > 4) {
					array_shift($sig);
				}
				$code[] = $t;
			}
		}
		return implode("\n", $code) . "\nSECTIONHTML\n" . preg_replace('/\s+/', '', $html) . "\nSECTIONJSZONES\n" . ( $jsLexer ? self::zones($jsZones) : '' );
	}

	/** @param list<string> $zones */
	private static function zones(array $zones): string
	{
		$out = '';
		foreach ($zones as $zi => $js) {
			$toks = null;
			$err  = '';
			foreach ([ \Peast\Peast::SOURCE_TYPE_MODULE, \Peast\Peast::SOURCE_TYPE_SCRIPT ] as $type) {
				try {
					$toks = \Peast\Peast::latest($js, [ 'comments' => true, 'sourceType' => $type, 'jsx' => true ])->tokenize();
					break;
				} catch (\Throwable $e) {
					$err = $e->getMessage();
				}
			}
			if ($toks === null) {
				$out .= "ZONE{$zi}:UNPARSEABLE:{$err}\n";
				continue;
			}
			$parts = [];
			foreach ($toks as $tk) {
				if ($tk->getType() !== 'Comment') {
					$parts[] = $tk->getType() . ':' . $tk->getValue();
				}
			}
			$out .= "ZONE{$zi}:" . implode('|', $parts) . "\n";
		}
		return $out;
	}

	/** CSS без комментариев и пробелов; строки и `url(...)` без кавычек не трогаются. */
	public static function css(string $s): string
	{
		$n   = strlen($s);
		$i   = 0;
		$out = '';
		while ($i < $n) {
			$c = $s[ $i ];
			if ($c === '"' || $c === "'") {
				$start = $i;
				$i++;
				while ($i < $n && $s[ $i ] !== $c && $s[ $i ] !== "\n") {
					$i += $s[ $i ] === '\\' ? 2 : 1;
				}
				$i++;
				$out .= substr($s, $start, $i - $start);
				continue;
			}
			if (( $c === 'u' || $c === 'U' ) && strcasecmp(substr($s, $i, 4), 'url(') === 0 && ( $i === 0 || preg_match('/[\w-]/', $s[ $i - 1 ]) !== 1 )) {
				$start = $i;
				$j     = $i + 4;
				while ($j < $n && ctype_space($s[ $j ])) {
					$j++;
				}
				if ($j < $n && $s[ $j ] !== '"' && $s[ $j ] !== "'") {
					$e   = strpos($s, ')', $j);
					$i   = $e === false ? $n : $e + 1;
					$out .= substr($s, $start, $i - $start);
					continue;
				}
			}
			if ($c === '/' && $i + 1 < $n && $s[ $i + 1 ] === '*') {
				$e = strpos($s, '*/', $i + 2);
				$i = $e === false ? $n : $e + 2;
				continue;
			}
			$out .= $c;
			$i++;
		}
		return (string) preg_replace('/\s+/', '', $out);
	}
}

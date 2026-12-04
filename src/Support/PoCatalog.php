<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/**
 * Reads a `.po` translation catalog (read-only, without writing). Strings remain in their file representation
 * (escaping such as `\"` and `\n` is not removed): this is how gettext prints them and how baseline files store them.
 * Line continuations (`"..."` on following lines) are joined; obsolete entries (`#~`) are skipped.
 */
final class PoCatalog
{
	/**
	 * @param list<array{id:string,plural:?string,str:array<int,string>}> $entries entries without the header
	 */
	private function __construct(public readonly array $entries, public readonly string $header)
	{
	}

	public static function parse(string $text): self
	{
		$entries = [];
		$header  = '';
		$cur     = null;
		$field   = null;
		foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $line) {
			if (trim($line) === '') {
				self::finish($cur, $entries, $header);
				$cur   = null;
				$field = null;
				continue;
			}
			if ($line[0] === '#') {
				continue;
			}
			if (preg_match('/^(msgctxt|msgid_plural|msgid|msgstr(?:\[(\d+)\])?)\s+"(.*)"\s*$/', $line, $m) === 1) {
				$key = $m[1];
				if (($key === 'msgid' || $key === 'msgctxt') && $cur !== null && $cur['str'] !== []) {
					self::finish($cur, $entries, $header);
					$cur = null;
				}
				$cur ??= [ 'ctx' => null, 'id' => '', 'plural' => null, 'str' => [], 'seen' => false ];
				$cur['seen'] = true;
				if ($key === 'msgctxt') {
					$cur['ctx'] = $m[3];
					$field      = 'ctx';
				} elseif ($key === 'msgid') {
					$cur['id'] = $m[3];
					$field     = 'id';
				} elseif ($key === 'msgid_plural') {
					$cur['plural'] = $m[3];
					$field         = 'plural';
				} else {
					$idx               = $m[2] !== '' ? (int) $m[2] : 0;
					$cur['str'][ $idx ] = $m[3];
					$field             = $idx;
				}
				continue;
			}
			if ($cur !== null && $field !== null && preg_match('/^\s*"(.*)"\s*$/', $line, $m) === 1) {
				if (is_int($field)) {
					$cur['str'][ $field ] .= $m[1];
				} else {
					$cur[ $field ] .= $m[1];
				}
			}
		}
		self::finish($cur, $entries, $header);
		return new self($entries, $header);
	}

	/**
	 * @param array{ctx:?string,id:string,plural:?string,str:array<int,string>,seen:bool}|null $cur
	 * @param list<array{id:string,plural:?string,str:array<int,string>}>                      $entries
	 */
	private static function finish(?array $cur, array &$entries, string &$header): void
	{
		if ($cur === null || ! $cur['seen']) {
			return;
		}
		if ($cur['ctx'] === null && $cur['id'] === '' && $cur['plural'] === null) {
			$header = $cur['str'][0] ?? '';
			return;
		}
		$entries[] = [ 'id' => $cur['id'], 'plural' => $cur['plural'], 'str' => $cur['str'] ];
	}

	/** Number of plural forms from the header; null if the `nplurals` header is absent. */
	public function nplurals(): ?int
	{
		return preg_match('/nplurals\s*=\s*(\d+)/', $this->header, $m) === 1 ? (int) $m[1] : null;
	}

	public function hasPlural(): bool
	{
		foreach ($this->entries as $e) {
			if ($e['plural'] !== null) {
				return true;
			}
		}
		return false;
	}
}

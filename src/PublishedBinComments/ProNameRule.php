<?php

declare(strict_types=1);

namespace Plathix\DevBin\PublishedBinComments;

/**
 * Правило «комментарий не называет PRO по имени». Единственный владелец — этот класс: у Free своего сканера
 * комментариев больше нет (комментарии режет санитайзер публикации), поэтому гейт не читает дерево Free.
 */
final class ProNameRule
{
	/** Формы записи имени (ключ → регулярное выражение). */
	public const SHAPES = [
		'word'       => '/\bpro\b/i',
		'underscore' => '/(?<![A-Za-z])pro(?=[_0-9])|(?<=[_0-9])pro(?![A-Za-z])/i',
		'camel'      => '/PRO(?=[A-Z][a-z])|(?<![A-Za-z])Pro(?=[A-Z])|(?<=[a-z])Pro(?![a-z])/',
		'cyrillic'   => '/(?<![\p{L}\p{N}_])ПРО(?![\p{L}\p{N}_])/u',
	];

	/** Фрагменты, которые вырезаются из строки комментария до проверки. */
	public const ALLOWLIST = [
		'/PL' . 'X-[A-Za-z0-9-]+/',
		'/\b(?:FileBird|Elementor) Pro\b/',
	];

	/** Строка комментария называет PRO (после вырезания допустимых фрагментов). */
	public function violates(string $line): bool
	{
		$probe = $line;
		foreach (self::ALLOWLIST as $pattern) {
			$probe = (string) preg_replace($pattern, '', $probe);
		}
		foreach (self::SHAPES as $shape) {
			if (preg_match($shape, $probe) === 1) {
				return true;
			}
		}
		return false;
	}
}

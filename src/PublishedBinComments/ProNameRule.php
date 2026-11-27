<?php

declare(strict_types=1);

namespace Plathix\DevBin\PublishedBinComments;

/**
 * Правило «комментарий не называет PRO по имени» — читается у единственного владельца, `ProNameInCommentsScanner`
 * в дереве Free. Своей копии регулярных выражений здесь нет: правка владельца сразу меняет этот гейт.
 */
final class ProNameRule
{
	/**
	 * @param array<string,string> $shapes    формы записи имени (ключ → регулярное выражение)
	 * @param list<string>         $allowlist фрагменты, которые вырезаются из строки комментария до проверки
	 */
	private function __construct(private readonly array $shapes, private readonly array $allowlist)
	{
	}

	/**
	 * @throws \RuntimeException владелец правила недоступен или не отдаёт формы
	 */
	public static function fromFreeRoot(string $freeRoot): self
	{
		$file = rtrim($freeRoot, '/') . '/tests/ProNameInCommentsScanner.php';
		if (! is_file($file)) {
			throw new \RuntimeException('нет владельца правила ' . $file);
		}
		require_once $file;
		$class = '\\Plathix\\Tests\\ProNameInCommentsScanner';
		if (! class_exists($class, false) || ! defined($class . '::SHAPES') || ! defined($class . '::ALLOWLIST')) {
			throw new \RuntimeException('владелец правила не отдаёт SHAPES и ALLOWLIST: ' . $file);
		}
		/** @var array<string,string> $shapes */
		$shapes = constant($class . '::SHAPES');
		/** @var list<string> $allow */
		$allow = constant($class . '::ALLOWLIST');
		return new self($shapes, $allow);
	}

	/** Строка комментария называет PRO (после вырезания допустимых фрагментов). */
	public function violates(string $line): bool
	{
		$probe = $line;
		foreach ($this->allowlist as $pattern) {
			$probe = (string) preg_replace($pattern, '', $probe);
		}
		foreach ($this->shapes as $shape) {
			if (preg_match($shape, $probe) === 1) {
				return true;
			}
		}
		return false;
	}
}

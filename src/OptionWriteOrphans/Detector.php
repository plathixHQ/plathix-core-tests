<?php

declare(strict_types=1);

namespace Plathix\DevBin\OptionWriteOrphans;

/**
 * Детектор write-only `wp_options` и transient: ключ пишется через `update_option` / `add_option` /
 * `OptionWrite::ifChanged` / `update_site_option` / `set_transient` с литеральным именем, а читателя с тем же
 * литералом (`get_option` / `get_site_option` / `get_transient`) в дереве нет.
 *
 * Не парсер PHP, а эвристика по литеральным аргументам плюс разбор `self::CONST` / `Class::CONST` по всему
 * просканированному дереву: сначала собирается карта «класс → константы со строковыми значениями», затем ссылки
 * разбираются по классу файла или названному классу. Неоднозначная ссылка у записи не засчитывается зелёной.
 * Предел: полностью динамическое имя ключа (`'plathix_' . $x`, `sprintf`, вызов хелпера как аргумент) не покрывается
 * ни у записи, ни у чтения.
 *
 * `OptionWrite::ifChanged` даёт только ключ записи: внутри обёртка сама делает `get_option` для сравнения, и
 * засчитать её чтение значило бы, что любая запись через обёртку удовлетворяет сама себя.
 */
final class Detector
{
	public const SCAN_DIRS = [ 'src', 'includes' ];

	public const SKIP_DIR_NAMES = [ 'node_modules', 'vendor', '__tests__' ];

	/** Значение константы, объявленной в одном классе дважды с разными значениями. */
	public const AMBIGUOUS = 'AMBIGUOUS';

	/**
	 * Ключи без читателя, подтверждённые как намеренно write-only; у каждого записана проверенная причина.
	 * Список по слагу плагина; у Free пуст.
	 *
	 * @var array<string,array<string,string>>
	 */
	public const KNOWN_WRITE_ONLY = [
		'plathix'     => [],
		'plathix-pro' => [
			'plathix_license_last_error' => 'write-only transient модуля License: читателя нет нигде в дереве; решение, добавить читателя или убрать запись, принадлежит контуру License, не этому детектору',
			'plathix_preset_onboarding'  => 'читатель — Free (PresetOnboarding::getState() и shouldShowWizard()); мастер PRO пишет только значение completed; ключ привязан к константе Free тестом WizardOutcomeTest',
		],
	];

	/**
	 * @return array{unresolved:list<string>,orphans:list<string>} неразобранные ссылки записи и ключи без читателя
	 * @throws \RuntimeException файл не читается
	 */
	public function detect(string $root, string $slug): array
	{
		$files = $this->files(rtrim($root, '/'));
		$index = $this->constIndex($files);
		$wOpt  = $this->collect($files, $index, [ 'update_option', 'add_option', 'OptionWrite::ifChanged' ]);
		$rOpt  = $this->collect($files, $index, [ 'get_option' ]);
		$wSite = $this->collect($files, $index, [ 'update_site_option' ]);
		$rSite = $this->collect($files, $index, [ 'get_site_option' ]);
		$wTr   = $this->collect($files, $index, [ 'set_transient' ]);
		$rTr   = $this->collect($files, $index, [ 'get_transient' ]);

		$unresolved = array_merge($wOpt['unresolved'], $wSite['unresolved'], $wTr['unresolved']);
		if ($unresolved !== []) {
			return [ 'unresolved' => $unresolved, 'orphans' => [] ];
		}
		$known   = self::KNOWN_WRITE_ONLY[ $slug ] ?? [];
		$orphans = array_merge(
			array_diff($wOpt['keys'], $rOpt['keys']),
			array_diff($wSite['keys'], $rSite['keys']),
			array_diff($wTr['keys'], $rTr['keys'])
		);
		$orphans = array_values(array_filter($orphans, static fn (string $key): bool => ! array_key_exists($key, $known)));
		sort($orphans, SORT_STRING);
		return [ 'unresolved' => [], 'orphans' => $orphans ];
	}

	/**
	 * @return list<string>
	 */
	private function files(string $root): array
	{
		$out = [];
		foreach (self::SCAN_DIRS as $dir) {
			$this->walk($root . '/' . $dir, $out);
		}
		return $out;
	}

	/**
	 * @param list<string> $out
	 */
	private function walk(string $dir, array &$out): void
	{
		if (! is_dir($dir)) {
			return;
		}
		$names = scandir($dir);
		foreach ($names === false ? [] : $names as $name) {
			if ($name === '.' || $name === '..') {
				continue;
			}
			$full = $dir . '/' . $name;
			if (is_dir($full)) {
				if (! in_array($name, self::SKIP_DIR_NAMES, true)) {
					$this->walk($full, $out);
				}
			} elseif (str_ends_with($name, '.php')) {
				$out[] = $full;
			}
		}
	}

	private function read(string $file): string
	{
		$text = @file_get_contents($file);
		if ($text === false) {
			throw new \RuntimeException('не прочитать ' . $file);
		}
		return $text;
	}

	/**
	 * @param  list<string> $files
	 * @return array{byClass:array<string,array<string,string>>,classOfFile:array<string,string>}
	 */
	private function constIndex(array $files): array
	{
		$byClass     = [];
		$classOfFile = [];
		$pending     = [];
		foreach ($files as $file) {
			$source = $this->read($file);
			if (preg_match('/\b(?:class|trait|interface)\s+([A-Za-z_][A-Za-z0-9_]*)/', $source, $m) !== 1) {
				continue;
			}
			$class                = $m[1];
			$classOfFile[ $file ] = $class;
			$byClass[ $class ]  ??= [];
			if (preg_match_all('/\b(?:(?:public|private|protected)\s+)?const\s+([A-Za-z_][A-Za-z0-9_]*)\s*=\s*([\'"])([A-Za-z0-9_.-]+)\2/', $source, $lit, PREG_SET_ORDER) > 0) {
				foreach ($lit as $d) {
					$byClass[ $class ][ $d[1] ] = $this->merge($byClass[ $class ], $d[1], $d[3]);
				}
			}
			if (preg_match_all('/\b(?:(?:public|private|protected)\s+)?const\s+([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(?:\\\\?[A-Za-z_][A-Za-z0-9_]*\\\\)*(self|[A-Za-z_][A-Za-z0-9_]*)::([A-Za-z_][A-Za-z0-9_]*)\s*;/', $source, $ref, PREG_SET_ORDER) > 0) {
				foreach ($ref as $d) {
					$pending[] = [ $class, $d[1], $d[2] === 'self' ? $class : $d[2], $d[3] ];
				}
			}
		}
		// Ссылка на литерал, не на другую ссылку: глубины один достаточно для найденной формы повторного экспорта.
		foreach ($pending as [ $class, $const, $refClass, $refConst ]) {
			$value = $byClass[ $refClass ][ $refConst ] ?? null;
			if ($value !== null && $value !== self::AMBIGUOUS) {
				$byClass[ $class ][ $const ] = $this->merge($byClass[ $class ], $const, $value);
			}
		}
		return [ 'byClass' => $byClass, 'classOfFile' => $classOfFile ];
	}

	/**
	 * @param array<string,string> $consts
	 */
	private function merge(array $consts, string $name, string $value): string
	{
		return isset($consts[ $name ]) && $consts[ $name ] !== $value ? self::AMBIGUOUS : $value;
	}

	/**
	 * @param  list<string> $files
	 * @param  array{byClass:array<string,array<string,string>>,classOfFile:array<string,string>} $index
	 * @param  list<string> $functions
	 * @return array{keys:list<string>,unresolved:list<string>}
	 */
	private function collect(array $files, array $index, array $functions): array
	{
		$keys       = [];
		$unresolved = [];
		$alt        = implode('|', array_map(static fn (string $f): string => preg_quote($f, '/'), $functions));
		$pattern    = '/\b(?:' . $alt . ')\(\s*(?:([\'"])([A-Za-z0-9_.-]+)\1|(?:\\\\?[A-Za-z_][A-Za-z0-9_]*\\\\)*(self|[A-Za-z_][A-Za-z0-9_]*)::([A-Za-z_][A-Za-z0-9_]*)(\s*\()?)/';
		foreach ($files as $file) {
			if (preg_match_all($pattern, $this->read($file), $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === 0) {
				continue;
			}
			foreach ($all as $m) {
				if ($m[2] !== null) {
					$keys[ $m[2] ] = true;
					continue;
				}
				if (( $m[5] ?? null ) !== null) {
					continue;
				}
				$refClass = (string) $m[3];
				$const    = (string) $m[4];
				$class    = $refClass === 'self' ? ( $index['classOfFile'][ $file ] ?? null ) : $refClass;
				$value    = $class !== null ? ( $index['byClass'][ $class ][ $const ] ?? null ) : null;
				if ($value !== null && $value !== self::AMBIGUOUS) {
					$keys[ $value ] = true;
				} else {
					$unresolved[ $refClass . '::' . $const . ' (' . $file . ')' ] = true;
				}
			}
		}
		return [ 'keys' => array_map('strval', array_keys($keys)), 'unresolved' => array_map('strval', array_keys($unresolved)) ];
	}
}

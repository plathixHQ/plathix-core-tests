<?php

declare(strict_types=1);

namespace Plathix\DevBin\I18nBuild;

/**
 * Сливает JSON-переводы по исходникам в JSON на каждый бандл (имя файла — md5 пути бандла), как их ищет
 * `wp_set_script_translations`. Исходный JSON, вошедший в бандл, удаляется; JSON, не покрытый `bundle_map`, — ошибка.
 */
final class BundleMerger
{
	/**
	 * @param array<string,list<string>> $bundleMap
	 * @param list<string>               $log       сообщения в порядке появления (stdout)
	 * @param list<string>               $errors    сообщения об ошибках (stderr)
	 * @return bool true — без ошибок
	 */
	public function merge(string $dir, string $domain, array $bundleMap, array &$log, array &$errors): bool
	{
		$dir     = rtrim($dir, '/');
		$failed  = false;
		$locales = [];
		foreach (glob($dir . '/' . $domain . '-*.po') ?: [] as $po) {
			$locales[] = (string) preg_replace('/^' . preg_quote($domain, '/') . '-|\.po$/', '', basename($po));
		}
		sort($locales, SORT_STRING);
		ksort($bundleMap, SORT_STRING);
		foreach ($locales as $locale) {
			$perSource = [];
			$files     = glob($dir . '/' . $domain . '-' . $locale . '-*.json') ?: [];
			sort($files, SORT_STRING);
			foreach ($files as $file) {
				$data   = json_decode((string) file_get_contents($file));
				$source = is_object($data) && is_string($data->source ?? null) ? $data->source : '';
				if (isset($bundleMap[ $source ])) {
					continue;
				}
				$perSource[] = [ $file, $source, $data ];
			}
			$consumed = [];
			foreach ($bundleMap as $bundle => $prefixes) {
				$matched = array_values(array_filter($perSource, static fn (array $p): bool => self::startsWithAny($p[1], $prefixes)));
				if ($matched === []) {
					continue;
				}
				$messages = [];
				$header   = null;
				foreach ($matched as [ , , $data ]) {
					$msgs = is_object($data) && is_object($data->locale_data ?? null) && is_object($data->locale_data->messages ?? null)
						? get_object_vars($data->locale_data->messages) : [];
					if ($header === null && ! empty($msgs[''])) {
						$header = $msgs[''];
					}
					foreach ($msgs as $key => $value) {
						if ((string) $key !== '') {
							$messages[ (string) $key ] = $value;
						}
					}
				}
				if ($header === null) {
					$errors[] = "merge_bundle_json: no source of bundle {$bundle} ({$locale}) carries the \"\" header — the translation build is incorrect";
					$failed   = true;
					continue;
				}
				$messages['']   = $header;
				$target         = $dir . '/' . $domain . '-' . $locale . '-' . md5($bundle) . '.json';
				$out            = [
					'translation-revision-date' => '',
					'generator'                 => 'build-i18n.sh (bundle merge)',
					'source'                    => $bundle,
					'domain'                    => 'messages',
					'locale_data'               => [ 'messages' => $messages ],
				];
				file_put_contents($target, json_encode(self::sorted($out), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_PRESERVE_ZERO_FRACTION));
				foreach ($matched as [ $file ]) {
					if (basename($file) !== basename($target)) {
						$consumed[ $file ] = true;
					}
				}
				$log[] = "merge_bundle_json: {$target} <- " . count($matched) . ' sources, ' . ( count($messages) - 1 ) . ' strings';
			}
			foreach (array_keys($consumed) as $file) {
				if (file_exists($file)) {
					unlink($file);
				}
			}
			$covered = array_merge(...array_values($bundleMap ?: [ [] ]));
			foreach ($perSource as [ $file, $source ]) {
				if (! self::startsWithAny($source, $covered)) {
					$errors[] = "merge_bundle_json: {$file} (source={$source}) is not covered by bundle_map — add the bundle/prefix to bin/build-i18n.config.json and a wp_set_script_translations call";
					$failed   = true;
				}
			}
		}
		return ! $failed;
	}

	/** @param list<string> $prefixes */
	private static function startsWithAny(string $text, array $prefixes): bool
	{
		foreach ($prefixes as $prefix) {
			if (str_starts_with($text, $prefix)) {
				return true;
			}
		}
		return false;
	}

	/** Рекурсивно сортирует ключи объектов (как `sort_keys=True`); порядок элементов списков не трогает. */
	private static function sorted(mixed $value): mixed
	{
		if (is_array($value) && array_is_list($value)) {
			return array_map([ self::class, 'sorted' ], $value);
		}
		if (is_object($value) || is_array($value)) {
			$pairs = is_object($value) ? get_object_vars($value) : $value;
			uksort($pairs, static fn (int|string $a, int|string $b): int => strcmp((string) $a, (string) $b));
			$result = new \stdClass();
			foreach ($pairs as $key => $item) {
				$result->{(string) $key} = self::sorted($item);
			}
			return $result;
		}
		return $value;
	}
}

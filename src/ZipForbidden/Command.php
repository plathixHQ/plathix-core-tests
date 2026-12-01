<?php

declare(strict_types=1);

namespace Plathix\DevBin\ZipForbidden;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\TreeFiles;

/**
 * Гейт запретных шаблонов: `verify-zip-forbidden <zip|каталог> <файл правил.json> [--kind=test|release]`.
 *
 * Исполнитель без знаний о продуктах: что именно запрещено, решает файл правил его владельца. Правило —
 * `{"id", "pattern", "hint", "mode", "skip_paths", "exclude_files", "release_only_files"}`:
 *   `pattern`  — PCRE без разделителей, ищется построчно в текстовых файлах артефакта;
 *   `mode`     — `all` (весь текст) или `code` (строки, начинающиеся — после отступа и `<?php` — с `//` или `*`, не считаются);
 *   `skip_paths` — шаблоны оболочки (`*.mo`, `**\/vendor\/**`), которые не просматриваются (по умолчанию `*.mo`, `*.min.js`);
 *   `exclude_files` — точечные исключения по имени файла (известные ложные срабатывания);
 *   `skip_in_test` — шаблоны путей, пропускаемые только в test-сборке (например `BUILD_INFO`);
 *   `skip_line_pattern` — строки, подходящие под шаблон, правилом не проверяются (точечное исключение вроде `# sweep:keep`);
 *   `only_paths` — если задан, правило применяется только к файлам по этим шаблонам (например `*.js`).
 * Пустой список правил, отсутствие артефакта или неверное выражение — отказ (код 2), а не «чисто». Печатаются все находки
 * (правило, файл, строка). Выход: 0 — чисто; 1 — находки; 2 — честно проверить нельзя.
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		$kind = 'test';
		$pos  = [];
		foreach ($args as $arg) {
			if (str_starts_with($arg, '--kind=')) {
				$kind = substr($arg, 7);
			} else {
				$pos[] = $arg;
			}
		}
		if (count($pos) !== 2 || ! in_array($kind, [ 'test', 'release' ], true)) {
			fwrite($err, "Usage: verify-zip-forbidden <zip|каталог> <файл правил.json> [--kind=test|release]\n");
			return 2;
		}
		try {
			$rules = $this->rules($pos[1]);
			$files = $this->files($pos[0]);
		} catch (\RuntimeException $e) {
			fwrite($err, 'verify-zip-forbidden: ' . $e->getMessage() . "\n");
			return 2;
		}
		$bad = [];
		foreach ($rules as $rule) {
			foreach ($files as $path => $text) {
				if ($this->skipped($path, $rule, $kind)) {
					continue;
				}
				foreach (explode("\n", $text) as $n => $line) {
					if ($rule['mode'] === 'code' && preg_match('~^\s*(<\?php\s+)?(//|\*)~', $line) === 1) {
						continue;
					}
					if ($rule['keep'] !== null && preg_match($rule['keep'], $line) === 1) {
						continue;
					}
					if (preg_match($rule['regex'], $line) === 1) {
						$bad[] = "[{$rule['id']}] {$path}:" . ( $n + 1 ) . ": {$rule['hint']}";
					}
				}
			}
		}
		foreach ($bad as $line) {
			fwrite($err, $line . "\n");
		}
		return $bad === [] ? 0 : 1;
	}

	/**
	 * @return list<array{keep:?string,id:string,regex:string,hint:string,mode:string,skip:list<string>,exclude:list<string>,skip_in_test:list<string>,only:list<string>}>
	 * @throws \RuntimeException
	 */
	private function rules(string $file): array
	{
		$data = json_decode((string) @file_get_contents($file), true);
		if (! is_array($data) || ! is_array($data['rules'] ?? null) || $data['rules'] === []) {
			throw new \RuntimeException("файл правил не прочитан или в нём нет правил: {$file}");
		}
		$out  = [];
		foreach ($data['rules'] as $i => $rule) {
			if (! is_array($rule) || ! is_string($rule['pattern'] ?? null) || $rule['pattern'] === '') {
				throw new \RuntimeException('у правила №' . ( $i + 1 ) . ' нет pattern');
			}
			$regex = '~' . str_replace('~', '\~', $rule['pattern']) . '~u';
			if (@preg_match($regex, '') === false) {
				throw new \RuntimeException('неверное регулярное выражение правила №' . ( $i + 1 ) . ': ' . $rule['pattern']);
			}
			$mode = (string) ( $rule['mode'] ?? 'all' );
			if (! in_array($mode, [ 'all', 'code' ], true)) {
				throw new \RuntimeException('у правила №' . ( $i + 1 ) . ' неизвестный mode: ' . $mode);
			}
			$keep = null;
			if (isset($rule['skip_line_pattern'])) {
				$keep = '~' . str_replace('~', '\\~', (string) $rule['skip_line_pattern']) . '~u';
				if (@preg_match($keep, '') === false) {
					throw new \RuntimeException('неверное регулярное выражение skip_line_pattern у правила №' . ( $i + 1 ));
				}
			}
			$out[] = [
				'keep'         => $keep,
				'id'           => (string) ( $rule['id'] ?? 'rule-' . ( $i + 1 ) ),
				'regex'        => $regex,
				'hint'         => (string) ( $rule['hint'] ?? $rule['pattern'] ),
				'mode'         => $mode,
				'skip'         => $this->strings($rule['skip_paths'] ?? null, [ '*.mo', '*.min.js' ]),
				'exclude'      => $this->strings($rule['exclude_files'] ?? null, []),
				'skip_in_test' => $this->strings($rule['skip_in_test'] ?? null, []),
				'only'         => $this->strings($rule['only_paths'] ?? null, []),
			];
		}
		return $out;
	}

	/**
	 * @param list<string> $default
	 * @return list<string>
	 */
	private function strings(mixed $value, array $default): array
	{
		return is_array($value) ? array_values(array_map('strval', $value)) : $default;
	}

	/** @param array{skip:list<string>,exclude:list<string>,skip_in_test:list<string>,only:list<string>} $rule */
	private function skipped(string $path, array $rule, string $kind): bool
	{
		if ($rule['only'] !== [] && ! $this->matchesAny($path, $rule['only'])) {
			return true;
		}
		return $this->matchesAny($path, array_merge($rule['skip'], $rule['exclude'], $kind === 'test' ? $rule['skip_in_test'] : []));
	}

	/** @param list<string> $globs */
	private function matchesAny(string $path, array $globs): bool
	{
		foreach ($globs as $glob) {
			$re = '~^' . str_replace([ '\*\*/', '\*\*', '\*', '\?' ], [ '(?:.*/)?', '.*', '[^/]*', '[^/]' ], preg_quote($glob, '~')) . '$~';
			if (preg_match($re, $path) === 1 || preg_match($re, basename($path)) === 1) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array<string,string> путь внутри артефакта → текст (двоичные файлы пропущены)
	 * @throws \RuntimeException
	 */
	private function files(string $artifact): array
	{
		$found = [];
		$take  = static function (string $path, string $text) use (&$found): void {
			if (! str_contains($text, "\0") && mb_check_encoding($text, 'UTF-8')) {
				$found[ $path ] = $text;
			}
		};
		if (is_dir($artifact)) {
			$base = rtrim($artifact, '/');
			foreach (TreeFiles::listAll($base) as $rel) {
				$take($rel, (string) file_get_contents($base . '/' . $rel));
			}
			return $found;
		}
		$zip = new \ZipArchive();
		if (! is_file($artifact) || $zip->open($artifact) !== true) {
			throw new \RuntimeException("артефакт не открыт: {$artifact}");
		}
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = (string) $zip->getNameIndex($i);
			if (! str_ends_with($name, '/')) {
				$take(preg_replace('~^[^/]+/~', '', $name) ?? $name, (string) $zip->getFromIndex($i));
			}
		}
		$zip->close();
		return $found;
	}
}

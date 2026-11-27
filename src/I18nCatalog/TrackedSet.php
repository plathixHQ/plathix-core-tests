<?php

declare(strict_types=1);

namespace Plathix\DevBin\I18nCatalog;

use Plathix\DevBin\Support\Process;

/**
 * Структурный инвариант слоя переводов: в git под `languages/` лежит один вид файлов — написанный человеком
 * каталог `<домен>-<локаль>.po`. Производное (`.pot`, `.mo`, json пакетов, файлы другой редакции, любой посторонний
 * файл) нельзя добавить случайно: механизм — собственный `.gitignore` репозитория (`languages/*` и разрешение для
 * канонического каталога).
 *
 *  T1 производные файлы этой и другой редакции игнорируются (git check-ignore);
 *  T2 канонический каталог любой локали НЕ игнорируется (новая локаль не требует правки .gitignore);
 *  T3 настоящий набор под `languages/` — ровно канонические каталоги;
 *  T4 мутация: прежний `.gitignore` со списком расширений ловится T1 — проверка не пустая.
 */
final class TrackedSet
{
	private const HASH = '0123456789abcdef0123456789abcdef';

	/**
	 * @return list<string> провалы проверок; пусто — всё держится
	 * @throws \RuntimeException нет конфига, .gitignore или git
	 */
	public function check(string $root): array
	{
		$root = rtrim($root, '/');
		$cfg  = Config::load($root);
		if (! is_file($root . '/.gitignore')) {
			throw new \RuntimeException($root . '/.gitignore is missing');
		}
		$gitignore = (string) file_get_contents($root . '/.gitignore');
		$first     = $cfg->locales[0];
		$failures  = [];

		$violations = $this->notIgnored($gitignore, $cfg->textDomain, $first);
		if ($violations !== []) {
			$failures[] = 'T1 these derived files can be added to git by accident: ' . implode(' ', $violations);
		}

		$bad = [];
		foreach ([ $first, 'de_DE', 'fr_FR' ] as $locale) {
			if ($this->isIgnored($gitignore, 'languages/' . $cfg->textDomain . '-' . $locale . '.po')) {
				$bad[] = $cfg->textDomain . '-' . $locale . '.po';
			}
		}
		if ($bad !== []) {
			$failures[] = 'T2 canonical catalog is ignored: ' . implode(' ', $bad);
		}

		$listing = Process::run([ 'git', '-C', $root, 'ls-files', '--', 'languages/' ]);
		if ($listing['code'] !== 0) {
			throw new \RuntimeException('git ls-files не выполнен: ' . trim($listing['output']));
		}
		$stray = [];
		foreach (array_filter(explode("\n", $listing['output'])) as $path) {
			if (preg_match('#^languages/' . preg_quote($cfg->textDomain, '#') . '-[a-z]{2}_[A-Z]{2}\.po$#', $path) !== 1) {
				$stray[] = $path;
			}
		}
		if ($stray !== []) {
			$failures[] = 'T3 tracked files that are not a canonical catalog: ' . implode(' ', $stray);
		}

		$old = "languages/*.pot\nlanguages/*.mo\nlanguages/" . $cfg->textDomain . '-' . $first . "-*.json\n";
		if ($this->notIgnored($old, $cfg->textDomain, $first) === []) {
			$failures[] = 'T4 mutation survived: the old-style .gitignore passes T1 — the case proves nothing';
		}
		return $failures;
	}

	/**
	 * Производные пути, которые данный `.gitignore` НЕ игнорирует.
	 *
	 * @return list<string>
	 */
	public function notIgnored(string $gitignore, string $domain, string $firstLocale): array
	{
		$other = str_ends_with($domain, '-pro') ? substr($domain, 0, -4) : $domain . '-pro';
		$paths = [
			"languages/{$domain}.pot", "languages/{$domain}-{$firstLocale}.mo", "languages/{$domain}-{$firstLocale}-" . self::HASH . '.json',
			"languages/{$domain}-de_DE.mo", "languages/{$domain}-de_DE-" . self::HASH . '.json', "languages/{$other}.pot",
			"languages/{$other}-{$firstLocale}.po", "languages/{$other}-{$firstLocale}.mo",
			"languages/{$other}-{$firstLocale}-" . self::HASH . '.json', "languages/{$domain}-{$firstLocale}.po.bak",
			"languages/{$domain}-{$firstLocale}.po~", 'languages/notes.txt',
		];
		return array_values(array_filter($paths, fn (string $path): bool => ! $this->isIgnored($gitignore, $path)));
	}

	private function isIgnored(string $gitignore, string $path): bool
	{
		$repo = sys_get_temp_dir() . '/plx-tracked-' . bin2hex(random_bytes(5));
		mkdir($repo . '/languages', 0777, true);
		try {
			$init = Process::run([ 'git', '-C', $repo, 'init', '-q', '.' ]);
			if ($init['code'] !== 0) {
				throw new \RuntimeException('git init не выполнен: ' . trim($init['output']));
			}
			file_put_contents($repo . '/.gitignore', $gitignore);
			return Process::run([ 'git', '-C', $repo, 'check-ignore', '-q', '--', $path ])['code'] === 0;
		} finally {
			$this->removeTree($repo);
		}
	}

	private function removeTree(string $dir): void
	{
		foreach (scandir($dir) ?: [] as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}
			$path = $dir . '/' . $item;
			is_dir($path) && ! is_link($path) ? $this->removeTree($path) : unlink($path);
		}
		rmdir($dir);
	}
}

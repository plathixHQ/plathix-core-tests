<?php

declare(strict_types=1);

namespace Plathix\DevBin\I18nBuild;

use Plathix\DevBin\I18nCatalog\Config;
use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Process;
use Plathix\DevBin\Support\TreeFiles;

/**
 * Генератор переводов: `build-i18n <корень репозитория> [--update-catalog|--check|--out=<каталог>]`.
 *
 * `--update-catalog` (по умолчанию) переписывает `languages/<домен>-<локаль>.po` каноническим видом;
 * `--check` сверяет файлы репозитория с тем, что записал бы генератор, и проверяет, что в git лежат только каталоги;
 * `--out=` собирает полный набор (`.po`, `.json` по бандлам, `.mo`) в каталог, не трогая репозиторий.
 * Внешние инструменты — WP-CLI с i18n-command и gettext; их наличие проверяется до работы.
 *
 * Выход: 0 — готово; 1 — каталог не совпадает с генератором / файл вне канона в git / сбой сборки;
 * 2 — честно выполнить нельзя (плохие аргументы, нет конфига, нет WP-CLI или gettext).
 */
final class Command implements Runnable
{
	private const REQUIRED_KEYS = [ 'text_domain', 'locales', 'source_paths', 'exclude_paths', 'bundle_map' ];

	private string $wpCli = 'wp';

	public function run(array $args, $out, $err): int
	{
		$root = array_shift($args);
		if ($root === null) {
			fwrite($err, "Usage: build-i18n <корень репозитория> [--update-catalog|--check|--out=<каталог>]\n");
			return 2;
		}
		$root = rtrim($root, '/');
		$mode = 'update';
		$dest = '';
		foreach ($args as $arg) {
			if ($arg === '--update-catalog') {
				$mode = 'update';
			} elseif ($arg === '--check') {
				$mode = 'check';
			} elseif (str_starts_with($arg, '--out=')) {
				$mode = 'build';
				$dest = substr($arg, 6);
				if ($dest !== '' && $dest[0] !== '/') {
					$dest = getcwd() . '/' . $dest;
				}
			} else {
				fwrite($err, "build-i18n: unknown argument: {$arg}\n");
				return 2;
			}
		}
		if ($mode === 'build' && $dest === '') {
			fwrite($err, "build-i18n: --out= needs a directory\n");
			return 2;
		}
		try {
			$raw = is_file($root . '/bin/build-i18n.config.json') ? json_decode((string) file_get_contents($root . '/bin/build-i18n.config.json'), true) : null;
			if (! is_array($raw) || array_diff(self::REQUIRED_KEYS, array_keys($raw)) !== []) {
				fwrite($err, "i18n config is invalid or missing: {$root}/bin/build-i18n.config.json\n");
				return 2;
			}
			$cfg = Config::load($root);
		} catch (\RuntimeException $e) {
			fwrite($err, $e->getMessage() . "\n");
			return 2;
		}
		$problem = $this->prerequisites($root, $cfg);
		if ($problem !== null) {
			fwrite($err, $problem . "\n");
			return 2;
		}
		$work = sys_get_temp_dir() . '/plx-build-i18n-' . bin2hex(random_bytes(5));
		mkdir($work, 0700);
		try {
			return match ($mode) {
				'update' => $this->update($root, $cfg, $work, $out),
				'check'  => $this->check($root, $cfg, $work, $err),
				default  => $this->build($root, $cfg, $dest, $out, $err),
			};
		} catch (\RuntimeException $e) {
			fwrite($err, $e->getMessage() . "\n");
			return 1;
		} finally {
			TreeFiles::remove($work);
		}
	}

	private function prerequisites(string $root, Config $cfg): ?string
	{
		$env = getenv('WP_CLI_BIN');
		if (is_string($env) && $env !== '') {
			$this->wpCli = $env;
		} elseif ($cfg->wpCliLocal !== null && is_executable($root . '/' . $cfg->wpCliLocal)) {
			$this->wpCli = $root . '/' . $cfg->wpCliLocal;
		}
		$found = str_contains($this->wpCli, '/') ? ( is_executable($this->wpCli) ? $this->wpCli : null ) : Process::which($this->wpCli);
		if ($found === null) {
			return "WP-CLI is required to build translations. Missing command: {$this->wpCli}\nInstall WP-CLI with the i18n-command package or set WP_CLI_BIN to its path.";
		}
		if (Process::run([ $this->wpCli, 'i18n', '--help' ], $root)['code'] !== 0) {
			return "WP-CLI i18n-command is required. '{$this->wpCli} i18n' is not available.";
		}
		$help = Process::run([ $this->wpCli, 'help', 'i18n', 'make-json' ], $root, [ 'WP_CLI_PAGER' => 'cat' ]);
		if (str_contains($help['output'], '--purge')) {
			return "i18n-command is older than v2.7: 'wp i18n make-json' still has --purge (default true)\nand would DELETE JS translations from .po files.\nUse the wp-cli named in bin/build-i18n.config.json (wp_cli_local) or upgrade the i18n-command package.";
		}
		$missing = Catalog::missingTools();
		if ($missing !== []) {
			return 'GNU gettext (' . implode(', ', $missing) . ") is required.\nInstall gettext: 'apt-get install gettext' or 'brew install gettext'.";
		}
		return null;
	}

	/** @throws \RuntimeException make-pot не выполнен */
	private function buildPot(string $root, Config $cfg, string $pot, mixed $echo = null): void
	{
		$run = Process::run([
			$this->wpCli, 'i18n', 'make-pot', '.', $pot,
			'--slug=' . $cfg->textDomain,
			'--domain=' . $cfg->textDomain,
			'--include=' . implode(',', $cfg->sourcePaths),
			'--exclude=' . implode(',', $cfg->excludePaths),
		], $root);
		if (is_resource($echo)) {
			fwrite($echo, $run['output']);
		}
		if ($run['code'] !== 0) {
			throw new \RuntimeException(trim($run['output']));
		}
		Catalog::normalizePot($pot);
	}

	private function source(string $root, Config $cfg, string $locale, string $pot): string
	{
		$catalog = $root . '/languages/' . $cfg->textDomain . '-' . $locale . '.po';
		return is_file($catalog) ? $catalog : $pot;
	}

	/** @throws \RuntimeException */
	private function writeCanonical(string $root, Config $cfg, string $pot, string $dir): void
	{
		foreach ($cfg->locales as $locale) {
			$merged = tempnam(sys_get_temp_dir(), 'plx-i18n');
			try {
				Catalog::merge($this->source($root, $cfg, $locale, $pot), $pot, (string) $merged);
				Catalog::canonicalize((string) $merged, $dir . '/' . $cfg->textDomain . '-' . $locale . '.po');
			} finally {
				@unlink((string) $merged);
			}
		}
	}

	/** @param resource $out */
	private function update(string $root, Config $cfg, string $work, $out): int
	{
		$pot = $work . '/' . $cfg->textDomain . '.pot';
		$this->buildPot($root, $cfg, $pot, $out);
		if (! is_dir($root . '/languages')) {
			mkdir($root . '/languages', 0777, true);
		}
		$this->writeCanonical($root, $cfg, $pot, $root . '/languages');
		fwrite($out, "build-i18n.sh: catalogs updated in languages/ — translate the empty msgstr entries, then commit languages/{$cfg->textDomain}-*.po.\n");
		return 0;
	}

	/** @param resource $err */
	private function check(string $root, Config $cfg, string $work, $err): int
	{
		$pot = $work . '/' . $cfg->textDomain . '.pot';
		$this->buildPot($root, $cfg, $pot);
		mkdir($work . '/expected');
		$this->writeCanonical($root, $cfg, $pot, $work . '/expected');
		$rc = 0;
		foreach ($cfg->locales as $locale) {
			$name     = $cfg->textDomain . '-' . $locale . '.po';
			$expected = $work . '/expected/' . $name;
			$actual   = $root . '/languages/' . $name;
			if (! is_file($actual)) {
				fwrite($err, "build-i18n.sh --check: languages/{$name} is missing.\n");
				$rc = 1;
				continue;
			}
			if (file_get_contents($expected) !== file_get_contents($actual)) {
				fwrite($err, "build-i18n.sh --check: languages/{$name} is not what 'bash bin/build-i18n.sh' writes (a code string missing, a stale string, or a non-canonical layout):\n");
				$diff = Process::run([ 'diff', '-u', $actual, $expected ]);
				fwrite($err, implode("\n", array_slice(explode("\n", rtrim($diff['output'], "\n")), 0, 60)) . "\n");
				$rc = 1;
			}
		}
		if (! $this->trackedLanguagesAreCatalogs($root, $cfg, $err)) {
			$rc = 1;
		}
		if ($rc !== 0) {
			fwrite($err, "Fix: bash bin/build-i18n.sh (rewrites the catalogs canonically), translate, commit languages/{$cfg->textDomain}-*.po.\n");
		}
		return $rc;
	}

	/** @param resource $err */
	private function trackedLanguagesAreCatalogs(string $root, Config $cfg, $err): bool
	{
		if (Process::run([ 'git', '-C', $root, 'rev-parse', '--is-inside-work-tree' ])['code'] !== 0) {
			return true;
		}
		$allowed = array_map(static fn (string $l): string => 'languages/' . $cfg->textDomain . '-' . $l . '.po', $cfg->locales);
		$ok      = true;
		foreach (explode("\n", Process::run([ 'git', '-C', $root, 'ls-files', '--', 'languages' ])['output']) as $file) {
			if ($file !== '' && ! in_array($file, $allowed, true)) {
				fwrite($err, "build-i18n.sh --check: {$file} is tracked, but only the catalogs languages/{$cfg->textDomain}-<locale>.po belong in git (everything else is a build output).\n");
				$ok = false;
			}
		}
		return $ok;
	}

	/**
	 * @param resource $out
	 * @param resource $err
	 */
	private function build(string $root, Config $cfg, string $dir, $out, $err): int
	{
		$dir = rtrim($dir, '/');
		if (! is_dir($dir)) {
			mkdir($dir, 0777, true);
		}
		$pot = $dir . '/' . $cfg->textDomain . '.pot';
		$this->buildPot($root, $cfg, $pot, $out);
		foreach ($cfg->locales as $locale) {
			Catalog::merge($this->source($root, $cfg, $locale, $pot), $pot, $dir . '/' . $cfg->textDomain . '-' . $locale . '.po');
		}
		foreach (glob($dir . '/' . $cfg->textDomain . '-*.json') ?: [] as $stale) {
			unlink($stale);
		}
		$json = Process::run([ $this->wpCli, 'i18n', 'make-json', $dir . '/' ], $root);
		fwrite($out, $json['output']);
		if ($json['code'] !== 0) {
			return 1;
		}
		$log    = [];
		$errors = [];
		$merged = ( new BundleMerger() )->merge($dir, $cfg->textDomain, $cfg->bundleMap, $log, $errors);
		foreach ($log as $line) {
			fwrite($out, $line . "\n");
		}
		foreach ($errors as $line) {
			fwrite($err, $line . "\n");
		}
		if (! $merged) {
			return 1;
		}
		$mo = Process::run([ $this->wpCli, 'i18n', 'make-mo', $dir . '/' ], $root);
		fwrite($out, $mo['output']);
		if ($mo['code'] !== 0) {
			return 1;
		}
		fwrite($out, "I18N_FILES\n");
		$files = array_values(array_filter(glob($dir . '/*') ?: [], 'is_file'));
		sort($files, SORT_STRING);
		foreach ($files as $file) {
			fwrite($out, $file . "\n");
		}
		return 0;
	}
}

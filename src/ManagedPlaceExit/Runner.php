<?php

declare(strict_types=1);

namespace Plathix\DevBin\ManagedPlaceExit;

/**
 * Инвариант «путь управляемого места не покидает владельца ни одним каналом»: возврат, аргумент, вызов платформы,
 * исключение, лог, дамп, сообщение рантайма — ни на успешном пути, ни на пути отказа.
 *
 * Детектор — периметр Free `tests/fixtures/managed-perimeter.php` того дерева Free, которое названо `$freeRoot`
 * (с его `tests/` и `vendor/`); проверяемый код — `src/` дерева `$root`. Один и тот же детектор судит код до
 * фикса (снимок) и после. Дерево продукта ничего не пишет: периметр работает в своём временном каталоге.
 */
final class Runner
{
	/** Результат: 0 — находок нет; 1 — находки; строки для печати. */
	public const CLEAN = 0;

	public const FINDINGS = 1;

	/**
	 * @return array{code:int,lines:list<string>}
	 * @throws \RuntimeException сканер не может работать (нет src, детектора, vendor; периметр не дал отчёта)
	 */
	public function run(string $freeRoot, string $root): array
	{
		$freeRoot = rtrim($freeRoot, '/');
		$detector = $freeRoot . '/tests/fixtures/managed-perimeter.php';
		if (! is_dir($root . '/src')) {
			throw new \RuntimeException("нет каталога src/ в корне '" . $root . "'");
		}
		if (! is_file($detector)) {
			throw new \RuntimeException('нет детектора ' . $detector);
		}
		if (! is_file($freeRoot . '/vendor/autoload.php') || ! is_file($freeRoot . '/vendor/antecedent/patchwork/Patchwork.php')) {
			throw new \RuntimeException('нет vendor/ (composer install) в ' . $freeRoot);
		}
		$rootAbs = (string) realpath($root);
		$work    = sys_get_temp_dir() . '/plathix-managed-exit.' . bin2hex(random_bytes(5));
		mkdir($work, 0700, true);
		try {
			return $this->execute($freeRoot, $rootAbs, $detector, $work);
		} finally {
			array_map('unlink', glob($work . '/*') ?: []);
			rmdir($work);
		}
	}

	/**
	 * @return array{code:int,lines:list<string>}
	 */
	private function execute(string $freeRoot, string $rootAbs, string $detector, string $work): array
	{
		// Загрузчик снимка: Patchwork первым (иначе функции платформы не подменить), затем Composer,
		// затем свой загрузчик в начало очереди — `Plathix\` из src/ корня, `Plathix\Tests\` из tests/ детектора.
		file_put_contents($work . '/prepend.php', <<<'PHP'
<?php
$plathix_scan_repo = (string) getenv( 'PLATHIX_SCAN_REPO' );
$plathix_scan_src  = (string) getenv( 'PLATHIX_SCAN_SRC' );
require $plathix_scan_repo . '/vendor/antecedent/patchwork/Patchwork.php';
require $plathix_scan_repo . '/vendor/autoload.php';
spl_autoload_register(
	static function ( string $class ) use ( $plathix_scan_repo, $plathix_scan_src ): void {
		$map = [ 'Plathix\\Tests\\' => $plathix_scan_repo . '/tests/', 'Plathix\\' => $plathix_scan_src . '/' ];
		foreach ( $map as $prefix => $dir ) {
			if ( str_starts_with( $class, $prefix ) ) {
				$file = $dir . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
				if ( is_file( $file ) ) {
					require $file;
				}
				return;
			}
		}
	},
	true,
	true
);
PHP);
		$cmd  = [ PHP_BINARY, '-d', 'auto_prepend_file=' . $work . '/prepend.php', '-d', 'display_errors=stderr', $detector ];
		$proc = proc_open(
			$cmd,
			[ 0 => [ 'file', '/dev/null', 'r' ], 1 => [ 'file', $work . '/report.json', 'w' ], 2 => [ 'file', $work . '/stderr.txt', 'w' ] ],
			$pipes,
			null,
			array_merge(getenv(), [ 'PLATHIX_SCAN_REPO' => $freeRoot, 'PLATHIX_SCAN_SRC' => $rootAbs . '/src' ])
		);
		if (! is_resource($proc)) {
			throw new \RuntimeException('периметр не запустился');
		}
		$exit = proc_close($proc);
		try {
			return $this->verdict((string) file_get_contents($work . '/report.json'), $rootAbs);
		} catch (\RuntimeException $e) {
			throw new \RuntimeException($e->getMessage() . '; код периметра ' . $exit . '; stderr: ' . substr((string) file_get_contents($work . '/stderr.txt'), 0, 2000), 0, $e);
		}
	}

	/**
	 * @return array{code:int,lines:list<string>}
	 */
	public function verdict(string $raw, string $rootAbs): array
	{
		$report = json_decode($raw, true);
		if (! is_array($report) || ! isset($report['called'], $report['findings']) || ! is_array($report['findings'])) {
			throw new \RuntimeException('периметр не дал отчёта');
		}
		$findings = $report['findings'];
		if ($findings === []) {
			if (array_sum(array_map('intval', (array) $report['called'])) === 0) {
				throw new \RuntimeException('периметр не вызвал ни одного метода');
			}
			return [ 'code' => self::CLEAN, 'lines' => [] ];
		}
		$lines = [];
		$paths = [];
		foreach ($findings as $finding) {
			$text    = is_string($finding) ? $finding : (string) json_encode($finding);
			$lines[] = $text;
			if (preg_match_all('/Plathix((?:\\\\[A-Za-z0-9_]+)+)/', $text, $m) > 0) {
				foreach ($m[1] as $class) {
					$file = 'src' . str_replace('\\', '/', $class) . '.php';
					if (is_file($rootAbs . '/' . $file)) {
						$paths[ $file ] = true;
					}
				}
			}
		}
		foreach (array_keys($paths) as $file) {
			$lines[] = 'path: ' . $file;
		}
		return [ 'code' => self::FINDINGS, 'lines' => $lines ];
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\ManagedPlaceExit;

use Plathix\DevBin\Support\Installation;

/**
 * Invariant “the managed-place path does not leave the owner through any channel”: return value, argument, platform call,
 * exception, log, dump, or runtime message — on neither the success path nor the failure path.
 *
 * The detector is the Free perimeter `tests/fixtures/managed-perimeter.php` of the Free tree named `$freeRoot`
 * (with its `tests/` and `vendor/`); the code under test is `src/` of the `$root` tree. The same detector evaluates
 * the code before the fix (snapshot) and after. The product tree is not written to: the perimeter operates in its own temporary directory.
 */
final class Runner
{
	/** Result: 0 — no findings; 1 — findings; lines to print. */
	public const CLEAN = 0;

	public const FINDINGS = 1;

	/**
	 * @return array{code:int,lines:list<string>}
	 * @throws \RuntimeException the scanner cannot operate (missing src, detector, or vendor; the perimeter produced no report)
	 */
	public function run(string $freeRoot, string $root): array
	{
		$freeRoot = rtrim($freeRoot, '/');
		$detector = $freeRoot . '/tests/fixtures/managed-perimeter.php';
		if (! is_dir($root . '/src')) {
			throw new \RuntimeException("missing src/ directory in root '" . $root . "'");
		}
		if (! is_file($detector)) {
			throw new \RuntimeException('missing detector ' . $detector);
		}
		if (! is_file($freeRoot . '/vendor/autoload.php')) {
			throw new \RuntimeException('missing vendor/ (composer install) in ' . $freeRoot);
		}
		// Patchwork and the test tools come from the installation this command runs from.
		Installation::path('antecedent/patchwork');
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
		// Snapshot loader: Patchwork first (otherwise platform functions cannot be replaced), then Composer,
		// then our loader at the front of the queue — `Plathix\` from the src/ root, `Plathix\Tests\` from the detector's tests/.
		file_put_contents($work . '/prepend.php', <<<'PHP'
<?php
$plathix_scan_repo = (string) getenv( 'PLATHIX_SCAN_REPO' );
$plathix_scan_src  = (string) getenv( 'PLATHIX_SCAN_SRC' );
require (string) getenv( 'PLATHIX_SCAN_PATCHWORK' );
require $plathix_scan_repo . '/vendor/autoload.php';
require (string) getenv( 'PLATHIX_SCAN_TOOLS_AUTOLOAD' );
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
			array_merge(getenv(), [
				'PLATHIX_SCAN_REPO'           => $freeRoot,
				'PLATHIX_SCAN_SRC'            => $rootAbs . '/src',
				'PLATHIX_SCAN_PATCHWORK'      => Installation::path('antecedent/patchwork') . '/Patchwork.php',
				'PLATHIX_SCAN_TOOLS_AUTOLOAD' => Installation::autoload(),
			])
		);
		if (! is_resource($proc)) {
			throw new \RuntimeException('the perimeter did not start');
		}
		$exit = proc_close($proc);
		try {
			return $this->verdict((string) file_get_contents($work . '/report.json'), $rootAbs);
		} catch (\RuntimeException $e) {
			throw new \RuntimeException($e->getMessage() . '; perimeter exit code ' . $exit . '; stderr: ' . substr((string) file_get_contents($work . '/stderr.txt'), 0, 2000), 0, $e);
		}
	}

	/**
	 * @return array{code:int,lines:list<string>}
	 */
	public function verdict(string $raw, string $rootAbs): array
	{
		$report = json_decode($raw, true);
		if (! is_array($report) || ! isset($report['called'], $report['findings']) || ! is_array($report['findings'])) {
			throw new \RuntimeException('the perimeter produced no report');
		}
		$findings = $report['findings'];
		if ($findings === []) {
			if (array_sum(array_map('intval', (array) $report['called'])) === 0) {
				throw new \RuntimeException('the perimeter did not call any methods');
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

<?php

declare(strict_types=1);

namespace Plathix\DevBin\TestIsolation;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Installation;

/**
 * Test isolation gate: `check-test-isolation <repository root> [<test directory>]`.
 *
 * Each `*Test.php` is run separately by phpunit, with its own temporary directory. Two classes of defects are caught:
 * a test that passes only in the full run (its dependency is declared in another file), and a test that
 * leaves residue in its temporary directory. The gate disables test bootstrap cleanup
 * (PLATHIX_TEST_TMP_CLEANUP=0), otherwise it would erase the residue before checking it.
 *
 * Exit: 0 — all files pass in isolation and leave nothing behind; 1 — a file fails (the run stops)
 * or leaves residue (residue is collected across all files); 2 — the check cannot be performed (phpunit, the test
 * directory, or a dedicated temporary directory is missing).
 */
final class Command implements Runnable
{
	/** @param string|null $phpunit PHPUnit entry script; by default, that of this installation (tests substitute a stub). */
	public function __construct(private readonly ?string $phpunit = null)
	{
	}

	public function run(array $args, $out, $err): int
	{
		if (count($args) < 1 || count($args) > 2) {
			fwrite($err, "Usage: check-test-isolation <repository root> [<test directory>]\n");
			return 2;
		}
		$root = rtrim($args[0], '/');
		$scan = $root . '/' . ($args[1] ?? 'tests');
		$rel  = rtrim($args[1] ?? 'tests', '/');
		try {
			// PHPUnit of the installation this command runs from, not the checked repository's vendor/.
			$bin = $this->phpunit ?? Installation::phpunit();
		} catch (\RuntimeException $e) {
			fwrite($err, 'check-test-isolation: ' . $e->getMessage() . "\n");
			return 2;
		}
		if (! is_file($bin)) {
			fwrite($err, "check-test-isolation: phpunit not found ({$bin}) — NO_DEP\n");
			return 2;
		}
		if (! is_dir($scan)) {
			fwrite($err, "check-test-isolation: test directory not found ({$scan}) — NO_DEP\n");
			return 2;
		}

		$files = $this->testFiles($scan);
		$base  = rtrim((string) ( getenv('TMPDIR') ?: sys_get_temp_dir() ), '/');
		$fail  = 0;
		foreach ($files as $file) {
			$own = $this->makeOwnTmp($base);
			if ($own === null) {
				fwrite($err, "check-test-isolation: failed to create a dedicated TMPDIR in {$base} (NO_DEP)\n");
				return 2;
			}
			[ $ok, $output ] = $this->runPhpunit($bin, $root, $file, $own);
			$residue         = $this->residue($own);
			$this->drop($own);
			$left = $residue === [] ? '' : implode(' ', $residue);
			if (! $ok) {
				fwrite($err, "\ncheck-test-isolation: FAILED isolated run {$file}\n{$output}\n");
				if ($left !== '') {
					fwrite($err, "check-test-isolation: {$file} left residue in its TMPDIR: {$left}\n");
				}
				return 1;
			}
			if ($left !== '') {
				fwrite($err, "check-test-isolation: {$file} left residue in its TMPDIR: {$left}\n");
				$fail = 1;
			}
		}
		if ($fail === 0) {
			fwrite($out, "check-test-isolation: OK — all {$rel}/**/*Test.php pass in isolation and leave no residue\n");
		}
		return $fail;
	}

	/** @return list<string> */
	private function testFiles(string $dir): array
	{
		$found    = [];
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $info) {
			if ($info->isFile() && str_ends_with($info->getFilename(), 'Test.php')) {
				$found[] = $info->getPathname();
			}
		}
		sort($found, SORT_STRING);
		return $found;
	}

	private function makeOwnTmp(string $base): ?string
	{
		for ($i = 0; $i < 5; $i++) {
			$dir = $base . '/plathix-isolation-tmp.' . bin2hex(random_bytes(4));
			if (@mkdir($dir, 0700)) {
				return $dir;
			}
		}
		return null;
	}

	/** @return array{0: bool, 1: string} */
	private function runPhpunit(string $bin, string $root, string $file, string $tmp): array
	{
		$env  = array_merge(getenv(), [ 'TMPDIR' => $tmp, 'PLATHIX_TEST_TMP_CLEANUP' => '0' ]);
		$log  = (string) tempnam(sys_get_temp_dir(), 'plx-isolation-log');
		$proc = proc_open(
			[ PHP_BINARY, $bin, '--no-coverage', $file ],
			[ 1 => [ 'file', $log, 'w' ], 2 => [ 'file', $log, 'a' ] ],
			$pipes,
			$root,
			$env
		);
		if (! is_resource($proc)) {
			@unlink($log);
			return [ false, 'failed to start phpunit' ];
		}
		$code   = proc_close($proc);
		$output = (string) file_get_contents($log);
		@unlink($log);
		return [ $code === 0, rtrim($output) ];
	}

	/** @return list<string> */
	private function residue(string $dir): array
	{
		$items = scandir($dir);
		return $items === false ? [] : array_values(array_diff($items, [ '.', '..' ]));
	}

	private function drop(string $dir): void
	{
		@chmod($dir, 0700);
		foreach (array_diff((array) scandir($dir), [ '.', '..' ]) as $name) {
			$path = $dir . '/' . $name;
			if (is_dir($path) && ! is_link($path)) {
				$this->drop($path);
			} else {
				@unlink($path);
			}
		}
		@rmdir($dir);
	}
}

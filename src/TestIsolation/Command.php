<?php

declare(strict_types=1);

namespace Plathix\DevBin\TestIsolation;

use Plathix\DevBin\Runnable;

/**
 * Гейт изоляции тестов: `check-test-isolation <корень репозитория> [<каталог тестов>]`.
 *
 * Каждый `*Test.php` прогоняется phpunit отдельно, со своим временным каталогом. Ловятся два класса дефектов:
 * тест, который проходит только в общем прогоне (его зависимость объявлена в чужом файле), и тест, который
 * оставляет мусор в своём временном каталоге. Очистку тестового bootstrap гейт отключает
 * (PLATHIX_TEST_TMP_CLEANUP=0), иначе она стёрла бы остаток до проверки.
 *
 * Выход: 0 — все файлы проходят изолированно и ничего не оставляют; 1 — файл падает (прогон останавливается)
 * или оставил остаток (остатки собираются по всем файлам); 2 — честно выполнить нельзя (нет phpunit, каталога
 * тестов или личного временного каталога).
 */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) < 1 || count($args) > 2) {
			fwrite($err, "Usage: check-test-isolation <корень репозитория> [<каталог тестов>]\n");
			return 2;
		}
		$root = rtrim($args[0], '/');
		$scan = $root . '/' . ($args[1] ?? 'tests');
		$rel  = rtrim($args[1] ?? 'tests', '/');
		$bin  = $root . '/vendor/bin/phpunit';
		if (! is_file($bin)) {
			fwrite($err, "check-test-isolation: vendor/bin/phpunit не найден ({$bin}) — NO_DEP\n");
			return 2;
		}
		if (! is_dir($scan)) {
			fwrite($err, "check-test-isolation: каталог тестов не найден ({$scan}) — NO_DEP\n");
			return 2;
		}

		$files = $this->testFiles($scan);
		$base  = rtrim((string) ( getenv('TMPDIR') ?: sys_get_temp_dir() ), '/');
		$fail  = 0;
		foreach ($files as $file) {
			$own = $this->makeOwnTmp($base);
			if ($own === null) {
				fwrite($err, "check-test-isolation: не удалось создать личный TMPDIR в {$base} (NO_DEP)\n");
				return 2;
			}
			[ $ok, $output ] = $this->runPhpunit($bin, $root, $file, $own);
			$residue         = $this->residue($own);
			$this->drop($own);
			$left = $residue === [] ? '' : implode(' ', $residue);
			if (! $ok) {
				fwrite($err, "\ncheck-test-isolation: FAILED изолированный прогон {$file}\n{$output}\n");
				if ($left !== '') {
					fwrite($err, "check-test-isolation: {$file} оставил в своём TMPDIR: {$left}\n");
				}
				return 1;
			}
			if ($left !== '') {
				fwrite($err, "check-test-isolation: {$file} оставил в своём TMPDIR: {$left}\n");
				$fail = 1;
			}
		}
		if ($fail === 0) {
			fwrite($out, "check-test-isolation: OK — все {$rel}/**/*Test.php проходят изолированно и не оставляют остатков\n");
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
			return [ false, 'не удалось запустить phpunit' ];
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

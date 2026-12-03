<?php

declare(strict_types=1);

namespace Plathix\DevBin\NoShell;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Process;

/**
 * CLI `check-no-shell [--include-spec] [DIR]`: в репозитории не должно быть shell-файлов. Смотрит ВСЕ отслеживаемые git файлы
 * каталога DIR (по умолчанию текущий): shell — расширение `.sh`/`.bash` либо shebang sh/bash/dash/zsh/ksh/ash/csh/tcsh/fish/busybox.
 * Untracked, ignored и симлинки не считаются: в репозиторий они не попадают.
 *
 * Каталог `spec/` по умолчанию не проверяется: это архив пакетов (отчёты и скрипты-свидетельства прошлых проверок), он не входит в
 * продукт и не исполняется. `--include-spec` проверяет и его. Число пропущенных там shell-файлов печатается в stderr.
 *
 * Выход: 0 — shell нет; 1 — найден (пути в stderr); 2 — проверку честно не выполнить (не git-репозиторий, неизвестный аргумент).
 */
final class Command implements Runnable
{
	private const SHEBANG = '~^#!\s*(?:/usr/bin/env\s+(?:-S\s+)?)?(?:\S*/)?(?:(?:ba|da|z|k|a|c|tc)?sh|fish|busybox)\b~';

	public function run(array $args, $out, $err): int
	{
		$includeSpec = false;
		$dir = null;
		foreach ($args as $arg) {
			if ($arg === '--include-spec') {
				$includeSpec = true;
			} elseif (str_starts_with($arg, '-') || $dir !== null) {
				fwrite($err, "check-no-shell: неизвестный аргумент «{$arg}». Использование: check-no-shell [--include-spec] [DIR]\n");
				return 2;
			} else {
				$dir = $arg;
			}
		}
		$dir ??= (string) getcwd();
		$listed = Process::runSplit([ 'git', '-C', $dir, 'ls-files', '-z' ]);
		if ($listed['code'] !== 0) {
			fwrite($err, "check-no-shell: {$dir} — не git-репозиторий или git недоступен; проверку выполнить нельзя\n");
			return 2;
		}
		$found = [];
		$skipped = 0;
		$total = 0;
		foreach (explode("\0", $listed['stdout']) as $path) {
			if ($path === '') {
				continue;
			}
			$full = $dir . '/' . $path;
			if (is_link($full) || ! is_file($full)) {
				continue;
			}
			++$total;
			if (! self::isShell($full, $path)) {
				continue;
			}
			if (! $includeSpec && str_starts_with($path, 'spec/')) {
				++$skipped;
				continue;
			}
			$found[] = $path;
		}
		if ($skipped > 0) {
			fwrite($err, "check-no-shell: spec/ — {$skipped} shell-файл(ов) архива пакетов не проверяются (--include-spec включает)\n");
		}
		if ($found !== []) {
			foreach ($found as $path) {
				fwrite($err, "shell: {$path}\n");
			}
			fwrite($err, 'check-no-shell: найдено shell-файлов: ' . count($found) . ". Shell в репозитории запрещён: перепишите на PHP/JS или удалите.\n");
			return 1;
		}
		fwrite($out, "check-no-shell: OK, файлов проверено: {$total}\n");
		return 0;
	}

	private static function isShell(string $full, string $path): bool
	{
		if (str_ends_with($path, '.sh') || str_ends_with($path, '.bash')) {
			return true;
		}
		$handle = fopen($full, 'rb');
		if ($handle === false) {
			return false;
		}
		$line = (string) fgets($handle, 201);
		fclose($handle);
		return preg_match(self::SHEBANG, $line) === 1;
	}
}

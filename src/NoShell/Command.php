<?php

declare(strict_types=1);

namespace Plathix\DevBin\NoShell;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Process;

/**
 * CLI `check-no-shell [--include-spec] [DIR]`: the repository must contain no shell files. It looks at ALL git-tracked files
 * of the directory DIR (the current one by default): shell means the extension `.sh`/`.bash` or a shebang sh/bash/dash/zsh/ksh/ash/csh/tcsh/fish/busybox.
 * Untracked, ignored files and symlinks do not count: they never reach the repository.
 *
 * The `spec/` directory is not checked by default: it is an archive of packages (reports and evidence scripts of past checks), it is not part of
 * the product and is never executed. `--include-spec` checks it too. The number of shell files skipped there is printed to stderr.
 *
 * Exit: 0 no shell; 1 found (paths on stderr); 2 the check cannot honestly be done (not a git repository, unknown argument).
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
				fwrite($err, "check-no-shell: unknown argument \"{$arg}\". Usage: check-no-shell [--include-spec] [DIR]\n");
				return 2;
			} else {
				$dir = $arg;
			}
		}
		$dir ??= (string) getcwd();
		$listed = Process::runSplit([ 'git', '-C', $dir, 'ls-files', '-z' ]);
		if ($listed['code'] !== 0) {
			fwrite($err, "check-no-shell: {$dir} is not a git repository or git is unavailable; the check cannot be done\n");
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
			fwrite($err, "check-no-shell: spec/ — {$skipped} shell file(s) of the package archive are not checked (--include-spec includes them)\n");
		}
		if ($found !== []) {
			foreach ($found as $path) {
				fwrite($err, "shell: {$path}\n");
			}
			fwrite($err, 'check-no-shell: shell files found: ' . count($found) . ". Shell is forbidden in the repository: rewrite in PHP/JS or delete.\n");
			return 1;
		}
		fwrite($out, "check-no-shell: OK, files checked: {$total}\n");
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

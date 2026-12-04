<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

/** Working copy of the Free tree: all mutant changes happen only here; the original tree is never changed on any exit. */
final class TreeCopy
{
	private const EXCLUDES = ['.git', 'node_modules', 'builds', 'scratch', 'playwright-report', 'test-results', 'spec', 'docs', '.local-tools'];

	public readonly string $work;
	public readonly string $copy;
	public readonly string $tmpdir;
	public readonly string $cacheFile;

	public function __construct(private string $root, private bool $keep)
	{
		$this->work      = sys_get_temp_dir() . '/plathix-mutate-' . getmypid() . '-' . bin2hex(random_bytes(3));
		$this->copy      = $this->work . '/tree';
		$this->tmpdir    = $this->work . '/tmp';
		$this->cacheFile = $this->work . '/result.cache';
	}

	/** @throws CannotRun */
	public function prepare(): void
	{
		if (!mkdir($this->copy, 0700, true) || !mkdir($this->tmpdir, 0700)) {
			throw new CannotRun("could not create {$this->work}");
		}
		register_shutdown_function([$this, 'cleanup']);
		if (function_exists('pcntl_signal')) {
			pcntl_async_signals(true);
			foreach ([SIGINT, SIGTERM, SIGHUP] as $sig) {
				pcntl_signal($sig, function (): void {
					$this->cleanup();
					exit(Command::EXIT_CANNOT);
				});
			}
		}
		$excludeArgs = '';
		$duExclude   = '';
		foreach (self::EXCLUDES as $e) {
			$excludeArgs .= ' --exclude=' . escapeshellarg('/' . $e);
			$duExclude   .= ' --exclude=' . escapeshellarg($e);
		}
		// Space: estimate the copy size (excluding excluded paths and vendor, which is linked) before copying.
		$estimateKb = (int) trim((string) shell_exec('du -sk' . $duExclude . ' ' . escapeshellarg($this->root) . ' 2>/dev/null | cut -f1'));
		$freeKb     = (int) (disk_free_space($this->work) / 1024);
		if ($estimateKb > 0 && $freeKb < (int) ($estimateKb * 1.5) + 204800) {
			throw new CannotRun(sprintf('not enough space in %s: need ≥ %.1f GB, %.1f GB free (the copy directory is set by TMPDIR)', dirname($this->work), ($estimateKb * 1.5 + 204800) / 1048576, $freeKb / 1048576));
		}
		$rsync = 'rsync -a' . $excludeArgs . ' --exclude=/vendor '
			. escapeshellarg($this->root . '/') . ' ' . escapeshellarg($this->copy . '/') . ' 2>&1';
		exec($rsync, $rsyncOut, $rsyncRc);
		if ($rsyncRc !== 0) {
			throw new CannotRun('copy rsync failed: ' . implode(' ', array_slice($rsyncOut, -3)));
		}
		// vendor: hard links (same filesystem) or a copy; autoload paths remain relative to the copy. Only files in
		// src/ are mutated; before writing a mutant, the link is broken (writeFresh), so the original is unchanged.
		exec('cp -al ' . escapeshellarg($this->root . '/vendor') . ' ' . escapeshellarg($this->copy . '/vendor') . ' 2>/dev/null', $o1, $linkRc);
		if ($linkRc !== 0) {
			exec('rm -rf ' . escapeshellarg($this->copy . '/vendor') . ' && cp -a ' . escapeshellarg($this->root . '/vendor') . ' ' . escapeshellarg($this->copy . '/vendor') . ' 2>&1', $o2, $cpRc);
			if ($cpRc !== 0) {
				throw new CannotRun('could not copy vendor: ' . implode(' ', array_slice($o2, -2)));
			}
		}
		// Tests only need node_modules for reading (CSS/JS scanners), so use a link instead of copying 1.2 GB.
		if (is_dir($this->root . '/node_modules')) {
			symlink($this->root . '/node_modules', $this->copy . '/node_modules');
		}
	}

	public function cleanup(): void
	{
		if (!$this->keep && is_dir($this->work)) {
			exec('rm -rf ' . escapeshellarg($this->work));
		}
	}

	/** Write a new file instead of modifying the inode: the hard link to the original tree must not change. */
	public static function writeFresh(string $path, string $content): void
	{
		@unlink($path);
		file_put_contents($path, $content);
	}
}

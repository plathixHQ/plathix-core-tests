<?php

declare(strict_types=1);

namespace Plathix\DevBin\Support;

/**
 * Reference for comparing the distribution with the sources: `git HEAD` files stripped of comments (`core-bin strip-comments`),
 * and `src/**.php` processed through php-scoper in an isolated directory. The sole owner of this preparation: it is
 * used by the artifact authenticity check and by the `phpcs:ignore` resilience check against reprinting.
 */
final class Reprint
{
	/**
	 * Reference: `git HEAD` files (with comments removed if `$strip`).
	 *
	 * @throws \RuntimeException
	 */
	public static function expectedTree(string $root, string $work, bool $strip = true): string
	{
		$tree = $work . '/expected';
		mkdir($tree, 0700);
		$archive = Process::run([ 'sh', '-c', 'git -C "$1" archive HEAD | tar -x -C "$2"', 'sh', $root, $tree ]);
		if ($archive['code'] !== 0) {
			throw new \RuntimeException('failed to export git HEAD: ' . trim($archive['output']));
		}
		if ($strip) {
			$run = Process::run([ 'node', CoreBin::script('strip-comments', $root), $tree, '--autoload=' . $root . '/vendor/autoload.php' ]);
			if ($run['code'] !== 0) {
				throw new \RuntimeException('failed to strip comments from the reference: ' . trim($run['output']));
			}
		}
		return $tree;
	}

	/**
	 * Reference `src/**.php` processed through php-scoper (and stripped of comments again if `$strip`).
	 *
	 * @throws \RuntimeException
	 */
	public static function scopedSrc(string $root, string $expected, string $work, bool $strip = true): string
	{
		// php-scoper reads --config relative to its working directory: the path must be absolute even if the root is `.`.
		$root   = (string) realpath($root);
		$bin    = $root . '/tools/vendor/bin/php-scoper';
		$config = $root . '/scoper.inc.php';
		if (! is_file($bin) || ! is_file($config) || ! is_dir($root . '/vendor/enshrined')) {
			throw new \RuntimeException('comparing src requires tools/vendor/bin/php-scoper, scoper.inc.php, and vendor/enshrined — comparison impossible');
		}
		$in  = $work . '/scoper-in';
		$out = $work . '/scoper-out';
		mkdir($in . '/vendor', 0700, true);
		$copy = Process::run([ 'cp', '-aL', $root . '/vendor/enshrined', $in . '/vendor/enshrined' ]);
		if ($copy['code'] !== 0 || ! is_dir($expected . '/src')) {
			throw new \RuntimeException('failed to prepare php-scoper input');
		}
		$copySrc = Process::run([ 'cp', '-a', $expected . '/src', $in . '/src' ]);
		if ($copySrc['code'] !== 0) {
			throw new \RuntimeException('failed to prepare src for php-scoper');
		}
		$run = Process::run([ $bin, 'add-prefix', '--config=' . $config, '--working-dir=' . $in, '--output-dir=' . $out, '--force', '--quiet' ]);
		if ($run['code'] !== 0) {
			throw new \RuntimeException('rerunning php-scoper on git HEAD failed — comparison of src is impossible');
		}
		if ($strip) {
			$cut = Process::run([ 'node', CoreBin::script('strip-comments', $root), $out . '/src', '--autoload=' . $root . '/vendor/autoload.php' ]);
			if ($cut['code'] !== 0) {
				throw new \RuntimeException('failed to strip comments from the php-scoper result');
			}
		}
		return $out;
	}
}

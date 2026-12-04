<?php

declare(strict_types=1);

namespace Plathix\DevBin\ZipContent;

use Plathix\DevBin\Runnable;

/**
 * Delivery-content gate: `verify-zip-content <zip|stage directory>`.
 *
 * Delivery text files contain neither (1) AI-tool names nor (2) internal IPv4 addresses — the standard private
 * ranges 10/8, 172.16/12, 192.168/16 and loopback 127/8; public addresses, names and `localhost` are not searched. The
 * vendor, `.mo`, `.min.js`, `.map` and binary files are not scanned. All findings are printed as `file:line`.
 * Exit codes: 0 — clean; 1 — findings; 2 — cannot verify reliably (arguments, artifact not opened).
 */
final class Command implements Runnable
{
	private const AI_TOOLING = '/claude|anthropic|chatgpt|copilot|codex/i';

	private const OCTET = '(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])';

	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 1) {
			fwrite($err, "Usage: verify-zip-content <zip|stage directory>\n");
			return 2;
		}
		try {
			$files = $this->files($args[0]);
		} catch (\RuntimeException $e) {
			fwrite($err, 'verify-zip-content: ' . $e->getMessage() . "\n");
			return 2;
		}
		$ip  = '/(?<![0-9.])(?:10(?:\.' . self::OCTET . '){3}|127(?:\.' . self::OCTET . '){3}|192\.168(?:\.' . self::OCTET . '){2}|172\.(?:1[6-9]|2[0-9]|3[01])(?:\.' . self::OCTET . '){2})(?![0-9])/';
		$bad = [];
		foreach ($files as $path => $text) {
			foreach (explode("\n", $text) as $n => $line) {
				if (preg_match(self::AI_TOOLING, $line) === 1) {
					$bad[] = 'BLOCKED: AI-tooling mention: ' . $path . ':' . ( $n + 1 ) . ': ' . trim($line);
				}
				if (preg_match($ip, $line, $m) === 1) {
					$bad[] = 'BLOCKED: internal IP address ' . $m[0] . ': ' . $path . ':' . ( $n + 1 );
				}
			}
		}
		foreach ($bad as $line) {
			fwrite($err, $line . "\n");
		}
		return $bad === [] ? 0 : 1;
	}

	/**
	 * @return array<string,string> path → contents of scanned text files
	 * @throws \RuntimeException
	 */
	private function files(string $artifact): array
	{
		$found = [];
		$take  = static function (string $path, string $text) use (&$found): void {
			if (preg_match('~(^|/)vendor/|\.mo$|\.min\.js$|\.map$~', $path) === 1 || str_contains($text, "\0")) {
				return;
			}
			$found[ $path ] = $text;
		};
		if (is_dir($artifact)) {
			$base = rtrim($artifact, '/');
			$it   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
			foreach ($it as $info) {
				if ($info->isFile()) {
					$take(substr($info->getPathname(), strlen($base) + 1), (string) file_get_contents($info->getPathname()));
				}
			}
			return $found;
		}
		$zip = new \ZipArchive();
		if (! is_file($artifact) || $zip->open($artifact) !== true) {
			throw new \RuntimeException("artifact not opened: {$artifact}");
		}
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = (string) $zip->getNameIndex($i);
			if (! str_ends_with($name, '/')) {
				$take($name, (string) $zip->getFromIndex($i));
			}
		}
		$zip->close();
		return $found;
	}
}

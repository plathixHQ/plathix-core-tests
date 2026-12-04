<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The test repository contains no internal process markers: tag references, issue numbers, organization and
 * owner names, private addresses, or tokens. The samples are assembled so that this file itself does not contain them as text.
 */
final class RepositoryHygieneTest extends TestCase
{
	/**
	 * @return array<string,string> check name → regular expression
	 */
	private static function patterns(): array
	{
		return [
			'internal reference tag'  => '/@internal' . '-ref/',
			'issue number in text'  => '/issue\s+#[0-9]/i',
			'internal package identifier' => '/\bPL' . 'X-[A-Za-z0-9]/',
			'owner organization name' => '/syber' . 'ed/i',
			'private IPv4'           => '/\b(?:10\.[0-9]{1,3}|192\.168|172\.(?:1[6-9]|2[0-9]|3[01]))\.[0-9]{1,3}\.[0-9]{1,3}\b/',
			'token'                  => '/(?:gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|AKIA[0-9A-Z]{16}|-----BEGIN [A-Z ]*PRIVATE KEY-----)/',
		];
	}

	/**
	 * @return list<string> relative repository file paths, excluding vendor, caches, and service directories
	 */
	private static function files(string $dir, string $prefix = ''): array
	{
		$out = [];
		foreach (scandir($dir) ?: [] as $name) {
			if ($name === '.' || $name === '..' || in_array($name, [ 'vendor', '.git', '.phpstan', '.phpunit.result.cache', 'composer.lock' ], true)) {
				continue;
			}
			$path = $dir . '/' . $name;
			// The publication profile and the sanitizer rules name the internal markers on purpose; they never ship (bin/ is assembled separately).
			if ($prefix === 'bin/' && str_starts_with($name, 'publish-') && str_ends_with($name, '.json')) {
				continue;
			}
			if (is_dir($path)) {
				array_push($out, ...self::files($path, $prefix . $name . '/'));
			} else {
				$out[] = $prefix . $name;
			}
		}
		return $out;
	}

	public function testRepositoryHasNoInternalMarkersAnywhere(): void
	{
		$root     = dirname(__DIR__);
		$findings = [];
		foreach (self::files($root) as $rel) {
			$text = (string) file_get_contents($root . '/' . $rel);
			foreach (self::patterns() as $label => $pattern) {
				if (preg_match($pattern, $text) === 1) {
					$findings[] = $rel . ': ' . $label;
				}
			}
		}
		self::assertSame([], $findings);
	}

	public function testEveryPatternActuallyCatchesItsMarker(): void
	{
		$samples = [
			'internal reference tag'  => '@internal' . '-ref(x)',
			'issue number in text'  => 'issue' . ' #12',
			'internal package identifier' => 'PL' . 'X-ABC-1',
			'owner organization name' => 'syber' . 'ed/plathix',
			'private IPv4'           => 'host 192.' . '168.1.5',
			'token'                  => 'ghp_' . str_repeat('a', 30),
		];
		foreach (self::patterns() as $label => $pattern) {
			self::assertSame(1, preg_match($pattern, $samples[ $label ]), 'sample does not catch: ' . $label);
		}
	}
}

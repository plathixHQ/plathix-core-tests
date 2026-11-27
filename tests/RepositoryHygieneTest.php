<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * В репозитории проверок нет внутренних пометок процесса: ссылок на теги, номера задач, имена организации и
 * владельца, частных адресов и токенов. Образцы собраны так, чтобы сам этот файл их текстом не содержал.
 */
final class RepositoryHygieneTest extends TestCase
{
	/**
	 * @return array<string,string> имя проверки → регулярное выражение
	 */
	private static function patterns(): array
	{
		return [
			'тег внутренней ссылки'  => '/@internal' . '-ref/',
			'номер задачи в тексте'  => '/issue\s+#[0-9]/i',
			'внутренний идентификатор пакета' => '/\bPL' . 'X-[A-Za-z0-9]/',
			'имя организации-владельца' => '/syber' . 'ed/i',
			'частный IPv4'           => '/\b(?:10\.[0-9]{1,3}|192\.168|172\.(?:1[6-9]|2[0-9]|3[01]))\.[0-9]{1,3}\.[0-9]{1,3}\b/',
			'токен'                  => '/(?:gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|AKIA[0-9A-Z]{16}|-----BEGIN [A-Z ]*PRIVATE KEY-----)/',
		];
	}

	/**
	 * @return list<string> относительные пути файлов репозитория, без vendor, кэшей и служебных каталогов
	 */
	private static function files(string $dir, string $prefix = ''): array
	{
		$out = [];
		foreach (scandir($dir) ?: [] as $name) {
			if ($name === '.' || $name === '..' || in_array($name, [ 'vendor', '.git', '.phpstan', '.phpunit.result.cache', 'composer.lock' ], true)) {
				continue;
			}
			$path = $dir . '/' . $name;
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
			'тег внутренней ссылки'  => '@internal' . '-ref(x)',
			'номер задачи в тексте'  => 'issue' . ' #12',
			'внутренний идентификатор пакета' => 'PL' . 'X-ABC-1',
			'имя организации-владельца' => 'syber' . 'ed/plathix',
			'частный IPv4'           => 'host 192.' . '168.1.5',
			'токен'                  => 'ghp_' . str_repeat('a', 30),
		];
		foreach (self::patterns() as $label => $pattern) {
			self::assertSame(1, preg_match($pattern, $samples[ $label ]), 'образец не ловит: ' . $label);
		}
	}
}

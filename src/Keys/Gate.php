<?php

declare(strict_types=1);

namespace Plathix\DevBin\Keys;

use Plathix\DevBin\Support\PluginContext;
use Plathix\DevBin\Support\TreeFiles;

/**
 * Ключи transient и кэша `plathix_*` не пишутся литералом в вызов и не присваиваются переменной мимо
 * владельца ключей. Шаблон 1 действует всегда; шаблон 2 — только если у репозитория есть владелец ключей
 * (у PRO его нет, и второго создавать ради гейта не нужно).
 */
final class Gate
{
	public const CALL_PATTERN = '/(set_transient|get_transient|delete_transient|wp_cache_(add|get|delete))\s*\(\s*[\'"][^\'"]*plathix_/';

	public const ASSIGN_PATTERN = '/(cache_key|CACHE_KEY|rate_key)\s*=\s*[\'"]plathix_/';

	public const SKIP = [ 'vendor', 'node_modules', 'assets', 'tests/PhpstanRules/fixtures' ];

	/**
	 * @return list<string> строки находок «путь:строка:текст»; пустой список — чисто
	 * @throws \RuntimeException проверку честно не выполнить (нет пути, нечитаемый файл)
	 */
	public function findCalls(PluginContext $ctx): array
	{
		return $this->find($ctx, self::CALL_PATTERN);
	}

	/**
	 * @return list<string>
	 * @throws \RuntimeException
	 */
	public function findAssignments(PluginContext $ctx): array
	{
		return $ctx->keysOwnerFile === '' ? [] : $this->find($ctx, self::ASSIGN_PATTERN);
	}

	/**
	 * @return list<string>
	 */
	private function find(PluginContext $ctx, string $pattern): array
	{
		$skip = self::SKIP;
		if ($ctx->keysOwnerFile !== '') {
			$skip[] = $ctx->keysOwnerFile;
		}
		$paths = [ 'src', 'tests', 'uninstall.php', $ctx->mainFile() ];
		foreach ($paths as $rel) {
			if (! file_exists($ctx->root . '/' . $rel)) {
				throw new \RuntimeException('нет пути ' . $rel . ' в ' . $ctx->root);
			}
		}
		$rows = [];
		foreach (TreeFiles::list($ctx->root, $paths, $skip) as $rel) {
			$text = @file_get_contents($ctx->root . '/' . $rel);
			if ($text === false) {
				throw new \RuntimeException('не прочитать ' . $rel);
			}
			if (str_contains($text, "\0")) {
				continue;
			}
			foreach (explode("\n", $text) as $i => $line) {
				if (preg_match($pattern, $line) === 1) {
					$rows[] = $rel . ':' . ( $i + 1 ) . ':' . $line;
				}
			}
		}
		return $rows;
	}
}

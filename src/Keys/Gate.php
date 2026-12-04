<?php

declare(strict_types=1);

namespace Plathix\DevBin\Keys;

use Plathix\DevBin\Support\PluginContext;
use Plathix\DevBin\Support\TreeFiles;

/**
 * Transient and cache keys `plathix_*` are not written as literals in calls or assigned to variables outside
 * the key owner. Pattern 1 always applies; pattern 2 applies only if the repository has a key owner
 * (PRO does not have one, and there is no need to create a second one just for the gate).
 */
final class Gate
{
	public const CALL_PATTERN = '/(set_transient|get_transient|delete_transient|wp_cache_(add|get|delete))\s*\(\s*[\'"][^\'"]*plathix_/';

	public const ASSIGN_PATTERN = '/(cache_key|CACHE_KEY|rate_key)\s*=\s*[\'"]plathix_/';

	public const SKIP = [ 'vendor', 'node_modules', 'assets', 'tests/PhpstanRules/fixtures' ];

	/**
	 * @return list<string> finding lines in the form "path:line:text"; an empty list means clean
	 * @throws \RuntimeException the check cannot be performed reliably (missing path, unreadable file)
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
				throw new \RuntimeException('missing path ' . $rel . ' in ' . $ctx->root);
			}
		}
		$rows = [];
		foreach (TreeFiles::list($ctx->root, $paths, $skip) as $rel) {
			$text = @file_get_contents($ctx->root . '/' . $rel);
			if ($text === false) {
				throw new \RuntimeException('cannot read ' . $rel);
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

<?php

declare(strict_types=1);

namespace Plathix\DevBin\InternalRefFormat;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Process;

/**
 * CLI `check-internal-ref-format [<корень репозитория>]` (замена `internal_ref_format.py`): формат тега внутренней ссылки
 * в файлах индекса (`git show :путь`, не рабочее дерево). Нарушения: пустой тег, тег без закрывающей скобки на той же строке,
 * вложенные скобки. Проверяются `*.php`, `*.js`, `*.css`, `*.md`, `*.sh`, `*.py`, `*.yml`, `*.yaml`, `*.json`.
 * Выход: 0 — чисто; 1 — нарушения (`pre-commit: путь:номер:строка` и итог в stderr); 2 — git не выполнился.
 */
final class Command implements Runnable
{
	private const EXTENSIONS = [ '.php', '.js', '.css', '.md', '.sh', '.py', '.yml', '.yaml', '.json' ];

	// Имя тега собрано из частей: целиком оно не должно встречаться в исходниках этого пакета.
	private const TAG = '@internal' . '-ref';

	public function run(array $args, $out, $err): int
	{
		if (count($args) > 1) {
			fwrite($err, "Usage: check-internal-ref-format [<корень репозитория>]\n");
			return 2;
		}
		$root  = $args[0] ?? '.';
		$names = Process::run([ 'git', '-C', $root, 'diff', '--cached', '--name-only', '-z', '--diff-filter=ACMR' ]);
		if ($names['code'] !== 0) {
			fwrite($err, 'check-internal-ref-format: git diff не выполнился: ' . trim($names['output']) . "\n");
			return 2;
		}
		$tag = preg_quote(self::TAG, '/');
		$bad = '/' . $tag . '\(\s*\)|' . $tag . '\([^)]*$|' . $tag . '\([^()]*\(/';
		$hit = false;
		foreach (explode("\0", $names['output']) as $path) {
			if ($path === '' || ! $this->watched($path)) {
				continue;
			}
			$shown = Process::run([ 'git', '-C', $root, 'show', ':' . $path ]);
			if ($shown['code'] !== 0) {
				continue;
			}
			foreach (explode("\n", $shown['output']) as $i => $line) {
				if (preg_match($bad, $line) === 1) {
					fwrite($err, 'pre-commit: ' . $path . ':' . ( $i + 1 ) . ':' . $line . "\n");
					$hit = true;
				}
			}
		}
		if ($hit) {
			fwrite($err, 'PRE-COMMIT BLOCKED (internal-ref): неверный формат ' . self::TAG . " (пустой тег, незакрытый на строке, вложенные скобки) — исправь до коммита.\n");
			return 1;
		}
		return 0;
	}

	private function watched(string $path): bool
	{
		foreach (self::EXTENSIONS as $ext) {
			if (str_ends_with($path, $ext)) {
				return true;
			}
		}
		return false;
	}
}

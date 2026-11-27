<?php

declare(strict_types=1);

namespace Plathix\DevBin\WpCliCommands;

use Plathix\DevBin\Runnable;


/** CLI резолвера подкоманд WP-CLI: `wp-cli-command-list <корень дерева>`; строки «Класс::метод=подкоманда». Выход: 0, 2 — не каталог. */
final class Command implements Runnable
{
	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 1) {
			fwrite($err, "usage: wp-cli-command-list <tree-root>\n");
			return 2;
		}
		try {
			$result = ( new Resolver() )->resolve($args[0]);
		} catch (\RuntimeException $e) {
			fwrite($err, 'wp-cli-command-list: ' . $e->getMessage() . "\n");
			return 2;
		}
		foreach ($result['warnings'] as $warning) {
			fwrite($err, 'wp-cli-command-list: ' . $warning . "\n");
		}
		foreach ($result['lines'] as $line) {
			fwrite($out, $line . "\n");
		}
		return 0;
	}
}

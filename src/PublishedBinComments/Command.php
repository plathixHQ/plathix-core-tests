<?php

declare(strict_types=1);

namespace Plathix\DevBin\PublishedBinComments;

use Plathix\DevBin\Runnable;


/**
 * CLI of the gate "comments of the published bin/* do not name PRO".
 *
 * Usage: `check-published-bin-comments <publish-script> <bin-dir> [<bin-dir> ...]`.
 * Exit: 0 no violations; 1 violations (a "name:line: text" line per violation); 2 the check cannot honestly be done.
 */
final class Command implements Runnable
{
	/**
	 * @param list<string> $args
	 * @param resource     $out
	 * @param resource     $err
	 */
	public function run(array $args, $out, $err): int
	{
		$rest = $args;
		if (count($rest) < 2) {
			fwrite($err, "Usage: check-published-bin-comments <publish-script> <bin-dir> [<bin-dir> ...]\n");
			return 2;
		}
		try {
			$scanner    = new Scanner(new ProNameRule());
			$violations = $scanner->scan($rest[0], array_slice($rest, 1));
		} catch (\RuntimeException $e) {
			fwrite($err, 'check-published-bin-comments: ' . $e->getMessage() . "\n");
			return 2;
		}
		foreach ($violations as $row) {
			fwrite($out, $row . "\n");
		}
		return $violations === [] ? 0 : 1;
	}
}

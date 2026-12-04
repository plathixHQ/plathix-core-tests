<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

/** The engine cannot run (code 2). $withVerdict — whether to print the final line “RESULT rc=2” and the step summary. */
final class CannotRun extends \RuntimeException
{
	public function __construct(string $message, public readonly bool $withVerdict = true)
	{
		parent::__construct($message);
	}
}

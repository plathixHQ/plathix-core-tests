<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

/** Final line for the admission log and summary in GITHUB_STEP_SUMMARY. */
final class Report
{
	/**
	 * @param resource $out
	 * @param resource $err
	 */
	public function __construct(private $out, private $err)
	{
	}

	/** One final line for the admission log: code and reason. */
	public function resultLine(int $code, string $reason): void
	{
		fwrite($this->out, "mutate-engine: RESULT rc={$code} reason: {$reason}\n");
	}

	/** Summary in GITHUB_STEP_SUMMARY (if the variable is set) — a markdown paragraph. */
	public function stepSummary(string $markdown): void
	{
		$file = getenv('GITHUB_STEP_SUMMARY');
		if (is_string($file) && $file !== '') {
			@file_put_contents($file, $markdown . "\n", FILE_APPEND);
		}
	}

	/** Message indicating inability to run; returns exit code 2. */
	public function cannot(CannotRun $e): int
	{
		fwrite($this->err, "mutate-engine: {$e->getMessage()}\n");
		if ($e->withVerdict) {
			$reason = trim((string) preg_replace('/\s+/', ' ', (string) strtok($e->getMessage(), "\n")));
			$this->resultLine(Command::EXIT_CANNOT, $reason);
			$this->stepSummary("### T10 mutation acceptance: COULD NOT RUN (rc=2)\n\n{$reason}");
		}
		return Command::EXIT_CANNOT;
	}
}

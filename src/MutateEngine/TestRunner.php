<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

/** Run Free tests in a copy of the tree. */
final class TestRunner
{
	public function __construct(private TreeCopy $tree, private string $testCmd, private int $memoryKb = Options::DEFAULT_MEMORY_KB)
	{
	}

	/**
	 * @return array{0:int,1:list<string>} exit code and output lines
	 * @throws CannotRun the run is broken (a tool error, not a failing test)
	 */
	public function run(int $timeout, bool $full): array
	{
		$extra = $full ? '' : ' --stop-on-defect';
		$cmd   = 'cd ' . escapeshellarg($this->tree->copy) . ' && ulimit -v ' . $this->memoryKb . ' && TMPDIR=' . escapeshellarg($this->tree->tmpdir) . ' timeout ' . $timeout . ' ' . $this->testCmd
			. ' --no-progress --colors=never --order-by=defects --cache-result --cache-result-file=' . escapeshellarg($this->tree->cacheFile) . $extra . ' 2>&1';
		$output = [];
		exec($cmd, $output, $rc);
		if ($rc !== 0 && $rc !== 124 && preg_match('/Unknown option|cannot be used|Cannot open file|Could not read XML|No tests executed|Option .* requires/i', implode("\n", $output))) {
			throw new CannotRun("the test run is broken (not a failing test, but a tool error), rc={$rc}:\n" . implode("\n", array_slice($output, -8)), false);
		}
		return [$rc, $output];
	}
}

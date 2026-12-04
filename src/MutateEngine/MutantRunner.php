<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

/** Run a single mutant: write to the copy, lint, run selected and full tests, restore the file. */
final class MutantRunner
{
	/** @var array{0:array<string,array<string,true>>,1:array<string,array<string,true>>}|null */
	private ?array $selIndex;
	/** @var array<string,array{0:string,1:string,2:string}|null> */
	private array $selCache = [];

	/** @param resource $err */
	public function __construct(
		private Options $o,
		private TreeCopy $tree,
		private TestRunner $runner,
		private string $testCmd,
		private $err,
	) {
		$this->selIndex = $o->select === 'deps' ? TestSelector::buildIndex($tree->copy) : null;
	}

	/**
	 * @param  array<string,mixed> $p plan line
	 * @return array{result:string,red:string}
	 * @throws CannotRun
	 */
	public function evaluate(array $p): array
	{
		$path     = $this->tree->copy . '/' . $p['file'];
		$original = (string) file_get_contents($this->o->root . '/' . $p['file']);
		$mutated  = substr($original, 0, $p['start']) . $p['text'] . substr($original, $p['end'] + 1);
		TreeCopy::writeFresh($path, $mutated);
		try {
			exec('php -l ' . escapeshellarg($path) . ' >/dev/null 2>&1', $lintOut, $lintRc);
			if ($lintRc !== 0) {
				return ['result' => 'INVALID', 'red' => ''];
			}
			[$rc, $out] = $this->runTests($p);
			$red = '';
			foreach ($out as $line) {
				if (preg_match('/^1\) (.+)$/', $line, $m)) {
					$red = $m[1];
					break;
				}
			}
			if ($rc === 0) {
				return ['result' => 'SURVIVED', 'red' => $red];
			}
			return ['result' => $rc === 124 ? 'CAUGHT(timeout)' : 'CAUGHT', 'red' => $red];
		} finally {
			TreeCopy::writeFresh($path, $original);
		}
	}

	/**
	 * @param  array<string,mixed> $p
	 * @return array{0:int,1:list<string>}
	 */
	private function runTests(array $p): array
	{
		$sel = $this->selection((string) $p['name']);
		if ($sel !== null) {
			TreeCopy::writeFresh($this->tree->copy . '/' . $sel[0], $sel[2]);
			try {
				[$rc, $out] = $this->runner->run($this->o->timeout, false);
			} finally {
				TreeCopy::writeFresh($this->tree->copy . '/' . $sel[0], $sel[1]);
			}
			if ($rc !== 0) {
				return [$rc, $out];
			}
		}
		// A green selected run does not prove that nobody notices; confirm with a full run.
		return $this->runner->run($this->o->timeout, false);
	}

	/** @return array{0:string,1:string,2:string}|null selected config for the mutation class, or null for a full run */
	private function selection(string $name): ?array
	{
		if ($this->selIndex === null || !str_contains($name, '::')) {
			return null;
		}
		$short = substr((string) strrchr('\\' . explode('::', $name)[0], '\\'), 1);
		if (!array_key_exists($short, $this->selCache)) {
			$picked = TestSelector::select($short, $this->selIndex[0], $this->selIndex[1], $this->o->selectDepth);
			$this->selCache[$short] = $picked === null ? null : TestSelector::selectionConfig($this->tree->copy, $this->testCmd, $picked);
			fwrite($this->err, "mutate-engine: select {$short} → " . ($picked === null ? 'full run' : count($picked) . ' test files') . "\n");
		}
		return $this->selCache[$short];
	}
}

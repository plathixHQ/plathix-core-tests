<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

use PhpParser\ParserFactory;
use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\Installation;

/**
 * mutate-engine — T10: acceptance of “Free needs this line now” (standards/free-pro-boundary-standard.md §1).
 *
 * For each Free engine function, applies one mutation in a COPY of the tree and runs the Free tests.
 * A mutation after which all tests are green is SURVIVED: no Free test notices the line/branch/parameter/field.
 *
 * Mutations (using the nikic/php-parser AST from Free's vendor, with edits by source-text positions):
 *   body    function body → return <type's default value> / throw;
 *   branch  each if / elseif / else branch, each match arm, each side of ?: and ?? → removed;
 *   param   each parameter → default value (assignment at the start of the body);
 *   field   each field in `return ['k' => …]` → removed;
 *   call    each statement that is a method/static call or `new` → removed;
 *   assign  each `$v = …;` → removed with every later statement of the same list that mentions `$v`;
 *   own     with --own-instance <Class>=<expr>: each other `new <Class>(…)` → <expr> (the product's own instance).
 * Markers: `@mutation-skip` in a function's docblock means the function is not mutated; parameters from --skip-params
 * (by default `taxonomy`, T11: taxonomy in the engine) are not mutated.
 *
 * Usage:
 *   mutate-engine <free-root> --scope changed|pro-called|all
 *       [--functions <file>] [--out <tsv>] [--base <ref>] [--paths <a,b,…>] [--skip-params <a,b>]
 *       [--exclusions <json>] [--mode block|report] [--json <file>]
 *       [--select none|deps] [--select-depth <n>] [--skip-baseline]
 *       [--skip-tests <regex-fragment>] [--test-cmd <cmd>] [--timeout <sec>] [--max-mutants <n>] [--memory-kb <kb>] [--list] [--keep-copy]
 *       [--own-instance <Class>=<expression>]
 * Without --paths the scope is the product's own PHP in every mode: the PSR-4 directories of its composer.json minus the
 * `dev_only_dirs` of its zip-profile.json; a product that declares none is code 2, never a guess. The test
 * command of every mutant runs under `ulimit -v` (--memory-kb, default 10485760): a mutant is deliberately broken code.
 * --select deps: first runs a mutant only against tests referring to the mutation's class and classes
 *   depending on it (up to --select-depth levels); red → CAUGHT; green → SURVIVED is confirmed by a full run
 *   (selection cannot produce a false SURVIVED, it only speeds up caught mutations). Selection >60% of tests or empty — full run.
 * --mode report: survivors do not fail the step (code 0), but are marked “REPORT” in the result line and summary; block (default) — code 1.
 * --json: machine-readable summary (counts, minutes, lines). GITHUB_STEP_SUMMARY (if set) receives a Markdown summary.
 * --exclusions: closed exclusion list — JSON array of records {function, line, mutation, detail?, reason, approved_by};
 *   an excluded mutation is not run and is counted separately (in the result line, summary, TSV, and JSON — not silently);
 *   a record matching no mutation of an existing function (stale) returns code 2.
 * --skip-baseline: do not run tests without mutations (Free admission has already run them on this candidate); a red baseline then
 *   appears as CAUGHT for all mutants — use only where a green baseline is guaranteed.
 * Codes: 0 — all mutations caught (or nothing to mutate in a narrow scope); 1 — there is a SURVIVED or an INVALID (a mutant that does not build: the place was not checked); 2 — cannot run
 * (including an empty `--scope all`: "nothing to check" on a full scan means wrong paths, not success; and a `@mutation-skip` without a reason).
 * The original tree is unchanged on every exit: all edits are made in a copy, and the copy is removed.
 */
final class Command implements Runnable
{
	public const EXIT_OK       = 0;
	public const EXIT_SURVIVED = 1;
	public const EXIT_CANNOT   = 2;

	public function run(array $args, $out, $err): int
	{
		$report = new Report($out, $err);
		$tree   = null;
		try {
			$o = Options::parse($args);
			$this->checkEnvironment($o);
			return $this->execute($o, $report, $out, $err, $tree);
		} catch (CannotRun $e) {
			return $report->cannot($e);
		} finally {
			$tree?->cleanup();
		}
	}

	/** @throws CannotRun */
	private function checkEnvironment(Options $o): void
	{
		// nikic/php-parser and PHPUnit come from the installation this command runs from,
		// not from the vendor/ of the checked repository — a plugin keeps its tools apart from its own dependencies.
		if (!class_exists(ParserFactory::class)) {
			throw new CannotRun('nikic/php-parser is not installed next to plathix-core-tests (NO_DEP)');
		}
		if ($o->testCmd === null) {
			try {
				Installation::phpunit();
			} catch (\RuntimeException $e) {
				throw new CannotRun($e->getMessage());
			}
		}
		foreach (['rsync', 'timeout'] as $bin) {
			if (trim((string) shell_exec('command -v ' . $bin)) === '') {
				throw new CannotRun("{$bin} is missing (NO_DEP)");
			}
		}
	}

	/**
	 * @param resource $out
	 * @param resource $err
	 * @throws CannotRun
	 */
	private function execute(Options $o, Report $report, $out, $err, ?TreeCopy &$tree): int
	{
		$testCmd = $o->testCmd ?? escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(Installation::phpunit());
		if ($o->skipTests !== null) {
			// Tests that fail in the unmutated copy for a reason unrelated to the engine (directory traversal order, etc.).
			$testCmd .= ' --filter ' . escapeshellarg('/^(?!.*(?:' . $o->skipTests . ')).*$/');
		}

		$planner = new Planner($o, (new ParserFactory())->createForNewestSupportedVersion());
		[$plan, $excluded] = $planner->plan();

		$tsv = $o->out !== null ? fopen($o->out, 'w') : null;
		if ($o->out !== null && $tsv === false) {
			throw new CannotRun("cannot open --out {$o->out}");
		}
		if ($tsv) {
			fwrite($tsv, "file\tfunction\tmutation\tline\tdetail\tresult\tred_test\n");
		}
		if ($plan === [] && $o->scope === 'all') {
			throw new CannotRun("scope all gave no engine function — the paths or the namespace list are wrong; \"nothing to check\" is false here");
		}
		if ($plan === []) {
			fwrite($out, "mutate-engine: scope '{$o->scope}' contains no engine functions to mutate — nothing to check\n");
			$report->resultLine(self::EXIT_OK, 'scope contains no engine functions — nothing to check');
			$report->stepSummary("### T10 mutation acceptance: nothing to check\n\nScope `{$o->scope}` contains no engine functions.");
			return self::EXIT_OK;
		}
		if ($o->list) {
			foreach ($plan as $p) {
				fwrite($out, sprintf("%s\t%s\t%s\t%d\t%s\n", $p['file'], $p['name'], $p['kind'], $p['line'], $p['detail']));
			}
			fwrite($out, sprintf("mutants: %d\n", count($plan)));
			return self::EXIT_OK;
		}

		$tree = new TreeCopy($o->root, $o->keepCopy);
		$tree->prepare();
		$runner = new TestRunner($tree, $testCmd, $o->memoryKb);

		// Baseline: tests in the copy must be green — otherwise a failing mutant proves nothing.
		if (!$o->skipBaseline) {
			[$baseRc, $baseOut] = $runner->run(1800, true);
			if ($baseRc !== 0) {
				throw new CannotRun("tests in the unmutated copy are failing (rc={$baseRc}) — mutations will prove nothing:\n" . implode("\n", array_slice($baseOut, -15)), false);
			}
		}

		// --- mutation run ---
		$mutants   = new MutantRunner($o, $tree, $runner, $testCmd, $err);
		$startedAt = microtime(true);
		$rows      = [];
		foreach ($excluded as $x) {
			$r      = [$x['row']['file'], $x['row']['name'], $x['row']['kind'], (string) $x['row']['line'], $x['row']['detail'], 'EXCLUDED', $x['reason'] . ' (approved by: ' . $x['approved_by'] . ')'];
			$rows[] = $r;
			if ($tsv) {
				fwrite($tsv, implode("\t", $r) . "\n");
			}
		}
		$survived = 0;
		$total    = 0;
		$invalid  = 0;
		foreach ($plan as $p) {
			$total++;
			['result' => $result, 'red' => $red] = $mutants->evaluate($p);
			if ($result === 'INVALID') {
				$invalid++;
			} elseif ($result === 'SURVIVED') {
				$survived++;
			}
			$row    = [$p['file'], $p['name'], $p['kind'], (string) $p['line'], $p['detail'], $result, $red];
			$rows[] = $row;
			if ($tsv) {
				fwrite($tsv, implode("\t", $row) . "\n");
			}
			if ($result !== 'CAUGHT' && $result !== 'CAUGHT(timeout)') {
				fwrite($out, implode("\t", $row) . "\n");
			}
		}
		$minutes = round((microtime(true) - $startedAt) / 60, 1);
		return $this->finish($o, $report, $out, $rows, $excluded, $planner->skipped(), $total, $survived, $invalid, $minutes);
	}

	/**
	 * @param resource                                                            $out
	 * @param list<list<string>>                                                  $rows
	 * @param list<array{row:array<string,mixed>,reason:string,approved_by:string}> $excluded
	 * @param list<string>                                                        $skipped functions under `@mutation-skip`, with reasons
	 */
	private function finish(Options $o, Report $report, $out, array $rows, array $excluded, array $skipped, int $total, int $survived, int $invalid, float $minutes): int
	{
		$caught  = $total - $survived - $invalid;
		$exCount = count($excluded);
		fwrite($out, sprintf("mutate-engine: scope=%s mutations=%d caught=%d SURVIVED=%d INVALID=%d excluded=%d minutes=%s mode=%s\n", $o->scope, $total, $caught, $survived, $invalid, $exCount, $minutes, $o->mode));
		$code   = ($survived > 0 || $invalid > 0) ? self::EXIT_SURVIVED : self::EXIT_OK; // MUT-EXIT: SURVIVED and INVALID (not checked) = violation (code 1)
		$report_ = false;
		if ($code === self::EXIT_SURVIVED && $o->mode === 'report') {
			$code    = self::EXIT_OK;
			$report_ = true;
		}
		$exNote = $exCount > 0 ? "; excluded by closed list: {$exCount}" : '';
		$reason = $survived === 0 && $invalid > 0
			? "{$invalid} of {$total} mutants not checked (INVALID — they do not build): the engine did not check these places{$exNote}"
			: ($survived === 0
				? "all {$caught} mutations caught{$exNote}"
				: ($report_ ? "REPORT: {$survived} of {$total} survived (step does not block)" : "{$survived} of {$total} survived: lines not noticed by Free tests") . $exNote);
		$report->resultLine($code, $reason);
		$summary = "### T10 mutation acceptance: " . ($survived === 0 && $invalid === 0 ? 'GREEN' : ($report_ ? 'REPORT (non-blocking)' : 'RED')) . "\n\n"
			. "| mutations | caught | survived | INVALID | excluded | minutes | mode |\n|---|---|---|---|---|---|---|\n"
			. "| {$total} | {$caught} | {$survived} | {$invalid} | {$exCount} | {$minutes} | {$o->mode} |\n";
		if ($exCount > 0) {
			$summary .= "\n**Excluded by closed list** (not silently):\n\n";
			foreach ($excluded as $x) {
				$summary .= "- `{$x['row']['name']}` line {$x['row']['line']} ({$x['row']['kind']}) — {$x['reason']}; approved by: {$x['approved_by']}\n";
			}
		}
		if ($skipped !== []) {
			$summary .= "\n**Functions under @mutation-skip** (not mutated, the reason is in the docblock):\n\n";
			foreach ($skipped as $why) {
				$summary .= "- {$why}\n";
			}
		}
		if ($survived > 0) {
			$summary .= "\n**Surviving mutations** (a line not used by any Free test):\n\n";
			foreach ($rows as $r) {
				if ($r[5] === 'SURVIVED') {
					$summary .= "- `{$r[0]}:{$r[3]}` `{$r[1]}` — {$r[4]}\n";
				}
			}
		}
		$report->stepSummary($summary);
		if ($o->json !== null) {
			$json = ['scope' => $o->scope, 'mode' => $o->mode, 'rc' => $code, 'reason' => $reason, 'mutants' => $total, 'caught' => $caught,
				'survived' => $survived, 'invalid' => $invalid, 'excluded' => $exCount, 'minutes' => $minutes,
				'rows' => array_map(static fn (array $r): array => ['file' => $r[0], 'function' => $r[1], 'mutation' => $r[2], 'line' => (int) $r[3], 'detail' => $r[4], 'result' => $r[5], 'red_test' => $r[6]], $rows)];
			file_put_contents($o->json, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
		}
		return $code;
	}
}

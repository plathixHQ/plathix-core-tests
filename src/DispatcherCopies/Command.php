<?php

declare(strict_types=1);

namespace Plathix\DevBin\DispatcherCopies;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\UnifiedDiff;

/**
 * CLI `check-dispatcher-copies [--reference <reference>] <copy of admission.yml>` (replaces `check_dispatcher_copies.py`): the delivery
 * dispatcher lives in `admission.yml` of several repositories, and a copy must not drift from the reference. Compared whole (without
 * comments): the step blocks pick, build, fast-forward main, delete deliver/<PACK>, finish; the job headers pick, build,
 * publish, finish; the `on:` and `concurrency:` blocks; `permissions:` (a copy may add only `issues: write`). Allowed:
 * the extra jobs oracle, t10, baseline-e2e and baseline-plan, one literal `echo "base=…"` line in the
 * fast-forward step, exactly one baseline line sequence in the build step and a `baseline:` line in the outputs of job build.
 * The reference defaults to `.github/workflows/admission.yml` of the current directory.
 * Exit: 0 matches; 1 drift (step/block and diff); 2 arguments, no file, or no object in the reference.
 */
final class Command implements Runnable
{
	private const BASE_OK = 'echo "base=$(gh api "repos/${{ github.repository }}/git/ref/heads/main" --jq .object.sha)" >> "$GITHUB_OUTPUT"';

	private const STEPS = [
		[ 'pick', '~^\s*id: pick\s*$~' ],
		[ 'build', '~name: build candidate from fresh main~' ],
		[ 'publish-ff', '~name: fast-forward main to this candidate~' ],
		[ 'publish-delete', '~name: delete deliver/<PACK>~' ],
		[ 'finish', '~name: result, red record, next dispatcher run~' ],
	];

	private const JOBS = [ 'pick', 'build', 'publish', 'finish' ];

	private const BASELINE_OUT = 'baseline: ${{ steps.build.outputs.baseline }}';

	private const BASELINE_SCOPE = [
		'CHANGED="$(git diff --no-renames --name-only "${BASE_SHA}" "${CANDIDATE}")"',
		"if rg -q '^(src|resources|includes)/|^(plathix\\.php|uninstall\\.php|composer\\.json|composer\\.lock)$' <<< \"\$CHANGED\"; then",
		'echo "baseline=true" >> "$GITHUB_OUTPUT"',
		"echo \"baseline e2e: \u{043D}\u{0443}\u{0436}\u{0435}\u{043D} (\u{0434}\u{0438}\u{0444}\u{0444} \u{0437}\u{0430}\u{0442}\u{0440}\u{0430}\u{0433}\u{0438}\u{0432}\u{0430}\u{0435}\u{0442} src/resources/includes \u{0438}\u{043B}\u{0438} \u{043A}\u{043E}\u{0440}\u{043D}\u{0435}\u{0432}\u{044B}\u{0435} \u{0444}\u{0430}\u{0439}\u{043B}\u{044B} \u{043F}\u{043B}\u{0430}\u{0433}\u{0438}\u{043D}\u{0430})\"",
		'else',
		'echo "baseline=false" >> "$GITHUB_OUTPUT"',
		"echo \"baseline e2e: \u{043D}\u{0435} \u{043D}\u{0443}\u{0436}\u{0435}\u{043D} (\u{0434}\u{0438}\u{0444}\u{0444} \u{043D}\u{0435} \u{0437}\u{0430}\u{0442}\u{0440}\u{0430}\u{0433}\u{0438}\u{0432}\u{0430}\u{0435}\u{0442} src/resources/includes \u{0438} \u{043A}\u{043E}\u{0440}\u{043D}\u{0435}\u{0432}\u{044B}\u{0435} \u{0444}\u{0430}\u{0439}\u{043B}\u{044B} \u{043F}\u{043B}\u{0430}\u{0433}\u{0438}\u{043D}\u{0430})\"",
		'fi',
	];

	private const EXTRA_JOBS = [ 'oracle', 't10', 'baseline-e2e', 'baseline-plan' ];

	private const VERDICT_NEEDS = [
		[ 'admission', 'pick' ],
		[ 'admission', 'oracle', 'pick' ],
		[ 'admission', 'baseline-e2e', 'oracle', 'pick' ],
		[ 'admission', 'build', 'pick' ],
		[ 'admission', 'build', 'oracle', 'pick' ],
		[ 'admission', 'baseline-e2e', 'build', 'oracle', 'pick' ],
		[ 'admission', 'baseline-e2e', 'build', 'pick' ],
	];

	private bool $bad = false;

	/** @var list<string> */
	private array $report = [];

	public function run(array $args, $out, $err): int
	{
		$reference = '.github/workflows/admission.yml';
		if (( $args[0] ?? '' ) === '--reference') {
			$reference = $args[1] ?? '';
			$args      = array_slice($args, 2);
		}
		$copy = $args[0] ?? '';
		if (! is_file($reference) || ! is_file($copy)) {
			fwrite($err, "Usage: check-dispatcher-copies [--reference <reference>] <copy of admission.yml> (file not found)\n");
			return 2;
		}
		try {
			[ $code, $lines ] = $this->compare(explode("\n", (string) file_get_contents($reference)), explode("\n", (string) file_get_contents($copy)), $reference);
		} catch (\RuntimeException $e) {
			fwrite($err, $e->getMessage() . "\n");
			return 2;
		}
		fwrite($out, implode("\n", $lines) . "\n");
		return $code;
	}

	/**
	 * @param list<string> $ref
	 * @param list<string> $copy
	 * @return array{0:int,1:list<string>}
	 * @throws \RuntimeException when the reference lacks the required object
	 */
	private function compare(array $ref, array $copy, string $refName): array
	{
		$this->bad    = false;
		$this->report = [];
		foreach (self::STEPS as [ $name, $pattern ]) {
			$r = $this->stepBlock($ref, $pattern);
			$c = $this->stepBlock($copy, $pattern);
			$this->cmp('step ' . $name, $r, $c, $refName, $name === 'publish-ff' ? self::BASE_OK : null);
			if ($c !== null && $name === 'publish-ff') {
				foreach ($c as $line) {
					if (preg_match('~^\s*echo "base=~', $line) === 1 && trim($line) !== self::BASE_OK) {
						$this->bad      = true;
						$this->report[] = 'DRIFT: the base= line in step publish-ff is not in the allowed literal form';
						break;
					}
				}
			}
		}
		foreach (self::JOBS as $job) {
			$this->cmp('header of job ' . $job, $this->jobHeader($ref, $job), $this->jobHeader($copy, $job), $refName);
		}
		$this->cmp('block on:', $this->topBlock($ref, 'on'), $this->topBlock($copy, 'on'), $refName);
		$this->cmp('block concurrency:', $this->topBlock($ref, 'concurrency'), $this->topBlock($copy, 'concurrency'), $refName);
		$refJobs  = $this->jobNames($ref);
		$copyJobs = $this->jobNames($copy);
		$extra    = array_values(array_diff(array_diff($copyJobs, $refJobs), self::EXTRA_JOBS));
		$missing  = array_values(array_diff($refJobs, $copyJobs));
		if ($extra !== [] || $missing !== []) {
			$this->bad      = true;
			$this->report[] = "DRIFT: job set: extra " . $this->pyList($extra) . ', missing ' . $this->pyList($missing) . " (only the added oracle and t10 (Free) are allowed)";
		}
		$verdict = $this->jobBlock($copy, 'admission-verdict');
		if ($verdict === null) {
			$this->bad      = true;
			$this->report[] = 'DRIFT: the copy has no job admission-verdict';
		} elseif (! $this->verdictOk($verdict)) {
			$this->bad      = true;
			$this->report[] = 'DRIFT: job admission-verdict does not check the result of admission (needs pick+admission (in the train and build), if always()&&found, comparison with success and exit 1)';
		}
		$refPerm  = $this->permissions($ref);
		$copyPerm = $this->permissions($copy);
		if (array_diff($refPerm, $copyPerm) !== [] || array_diff($copyPerm, $refPerm, [ 'issues: write' ]) !== []) {
			$this->bad      = true;
			$this->report[] = 'DRIFT: permissions: reference ' . $this->pyList($refPerm) . ', copy ' . $this->pyList($copyPerm) . ' (only the addition of issues: write is allowed)';
		}
		if ($this->bad) {
			$this->report[] = 'check-dispatcher-copies: the copy has drifted from the reference — fix the copy (or update the reference in the Canon and carry it into all three)';
			return [ 1, $this->report ];
		}
		$this->report[] = "check-dispatcher-copies: the steps, job headers, on/concurrency/permissions of the dispatcher match the reference";
		return [ 0, $this->report ];
	}

	/**
	 * @param list<string>|null $ref
	 * @param list<string>|null $copy
	 * @throws \RuntimeException
	 */
	private function cmp(string $name, ?array $ref, ?array $copy, string $refName, ?string $allow = null): void
	{
		if ($copy !== null && $name === 'step build') {
			$copy = $this->dropSequence($copy, self::BASELINE_SCOPE);
		}
		if ($copy !== null && $name === 'header of job build') {
			$copy = array_values(array_filter($copy, static fn (string $l): bool => trim($l) !== self::BASELINE_OUT));
		}
		if ($ref === null) {
			throw new \RuntimeException("check-dispatcher-copies: object {$name} is not in the reference {$refName}");
		}
		if ($copy === null) {
			$this->report[] = 'DRIFT: the copy lacks ' . $name;
			$this->bad      = true;
			return;
		}
		if ($allow !== null) {
			$copy = array_values(array_filter($copy, static fn (string $l): bool => trim($l) !== $allow));
		}
		if ($ref !== $copy) {
			$this->bad      = true;
			$this->report[] = "DRIFT: {$name} differs from the reference:";
			foreach (array_slice(UnifiedDiff::lines($ref, $copy, 'reference', 'copy'), 0, 24) as $line) {
				$this->report[] = '  ' . $line;
			}
		}
	}

	/**
	 * @param list<string> $lines
	 * @return list<string>
	 */
	private function clean(array $lines): array
	{
		$out = [];
		foreach ($lines as $line) {
			$line = rtrim($line);
			if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
				continue;
			}
			$out[] = $line;
		}
		return $out;
	}

	private function indent(string $line): int
	{
		return strlen($line) - strlen(ltrim($line));
	}

	/**
	 * @param list<string> $lines
	 * @return list<string>|null
	 */
	private function stepBlock(array $lines, string $pattern): ?array
	{
		$index = null;
		foreach ($lines as $k => $line) {
			if (preg_match($pattern, $line) === 1) {
				$index = $k;
				break;
			}
		}
		if ($index === null) {
			return null;
		}
		$start = $index;
		while ($start > 0 && preg_match('~^\s*- ~', $lines[ $start ]) !== 1) {
			$start--;
		}
		$level = $this->indent($lines[ $start ]);
		$end   = $start + 1;
		$count = count($lines);
		while ($end < $count) {
			$line = $lines[ $end ];
			if (trim($line) !== '' && ! str_starts_with(ltrim($line), '#')) {
				$current = $this->indent($line);
				if ($current <= $level && ( preg_match('~^\s*- ~', $line) === 1 || $current < $level )) {
					break;
				}
			}
			$end++;
		}
		return $this->clean(array_slice($lines, $start, $end - $start));
	}

	/** @param list<string> $lines */
	private function jobStart(array $lines, string $name): ?int
	{
		foreach ($lines as $k => $line) {
			if (preg_match('~^  ' . preg_quote($name, '~') . ':\s*$~', $line) === 1) {
				return $k;
			}
		}
		return null;
	}

	/**
	 * @param list<string> $lines
	 * @return list<string>|null
	 */
	private function jobHeader(array $lines, string $name): ?array
	{
		$start = $this->jobStart($lines, $name);
		if ($start === null) {
			return null;
		}
		$out = [];
		foreach (array_slice($lines, $start) as $line) {
			if (preg_match('~^    steps:\s*$~', $line) === 1) {
				break;
			}
			if ($out !== [] && preg_match('~^  [a-z][a-z0-9-]*:\s*$~', $line) === 1) {
				break;
			}
			$out[] = $line;
		}
		return $this->clean($out);
	}

	/**
	 * @param list<string> $lines
	 * @return list<string>|null
	 */
	private function jobBlock(array $lines, string $name): ?array
	{
		$start = $this->jobStart($lines, $name);
		if ($start === null) {
			return null;
		}
		$block = [];
		foreach (array_slice($lines, $start) as $line) {
			if ($block !== [] && preg_match('~^  [a-z][a-z0-9-]*:\s*$~', $line) === 1) {
				break;
			}
			$block[] = $line;
		}
		return $this->clean($block);
	}

	/**
	 * @param list<string> $lines
	 * @return list<string>|null
	 */
	private function topBlock(array $lines, string $key): ?array
	{
		$start = null;
		foreach ($lines as $k => $line) {
			if (preg_match('~^' . preg_quote($key, '~') . ':~', $line) === 1) {
				$start = $k;
				break;
			}
		}
		if ($start === null) {
			return null;
		}
		$out = [ $lines[ $start ] ];
		foreach (array_slice($lines, $start + 1) as $line) {
			if (trim($line) !== '' && ! in_array($line[0], [ ' ', "\t", '#' ], true)) {
				break;
			}
			$out[] = $line;
		}
		return $this->clean($out);
	}

	/**
	 * @param list<string> $lines
	 * @param list<string> $sequence
	 * @return list<string>
	 */
	private function dropSequence(array $lines, array $sequence): array
	{
		$stripped = array_map('trim', $lines);
		$size     = count($sequence);
		for ($i = 0; $i + $size <= count($lines); $i++) {
			if (array_slice($stripped, $i, $size) === $sequence) {
				return array_merge(array_slice($lines, 0, $i), array_slice($lines, $i + $size));
			}
		}
		return $lines;
	}

	/**
	 * @param list<string> $lines
	 * @return list<string>
	 */
	private function jobNames(array $lines): array
	{
		$start = null;
		foreach ($lines as $k => $line) {
			if (preg_match('~^jobs:\s*$~', $line) === 1) {
				$start = $k;
				break;
			}
		}
		$text = implode("\n", $start === null ? [] : array_slice($lines, $start));
		preg_match_all('~^  ([a-z][a-z0-9_-]*):\s*$~m', $text, $m);
		$names = array_values(array_unique($m[1]));
		sort($names, SORT_STRING);
		return $names;
	}

	/** @param list<string> $block */
	private function verdictOk(array $block): bool
	{
		$text  = implode("\n", $block);
		$needs = [];
		foreach ($block as $line) {
			if (preg_match('~^    needs:\s*\[([^\]]*)\]\s*$~', $line, $m) === 1) {
				$needs[] = $m[1];
			}
		}
		$needsOk = false;
		if (count($needs) === 1) {
			$set = array_values(array_unique(array_map('trim', explode(',', $needs[0]))));
			sort($set, SORT_STRING);
			$needsOk = in_array($set, self::VERDICT_NEEDS, true);
		}
		$condOk   = preg_match("~if:\\s*\\$\\{\\{\\s*always\\(\\)\\s*&&\\s*needs\\.pick\\.outputs\\.found == 'true'\\s*\\}\\}~", $text) === 1;
		$resultOk = preg_match('~(needs\.admission\.result|ADMISSION_RESULT)~', $text) === 1 && preg_match('~[!=]=\s*"?success"?~', $text) === 1 && str_contains($text, 'exit 1');
		return $needsOk && $condOk && $resultOk;
	}

	/**
	 * @param list<string> $lines
	 * @return list<string>
	 */
	private function permissions(array $lines): array
	{
		$set = array_values(array_unique(array_map('trim', array_slice($this->topBlock($lines, 'permissions') ?? [], 1))));
		sort($set, SORT_STRING);
		return $set;
	}

	/** @param list<string> $items */
	private function pyList(array $items): string
	{
		return '[' . implode(', ', array_map(static fn (string $s): string => "'" . $s . "'", $items)) . ']';
	}
}

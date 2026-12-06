<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\DispatcherCopies\Command;

/** A dispatcher copy against the reference: a fixture admission.yml, allowed differences and planted drift. */
final class DispatcherCopiesCommandTest extends TestCase
{
	private const BASE = 'echo "base=$(gh api "repos/${{ github.repository }}/git/ref/heads/main" --jq .object.sha)" >> "$GITHUB_OUTPUT"';

	private const REF = <<<'YML'
name: admission
on:
  workflow_dispatch:
  push:
    branches: ['deliver/**']
concurrency:
  group: admission
permissions:
  contents: write
jobs:
  pick:
    runs-on: [self-hosted]
    timeout-minutes: 5
    steps:
      # comment
      - name: pick
        id: pick
        run: |
          git fetch -q --prune origin main
  build:
    needs: [pick]
    runs-on: [self-hosted]
    outputs:
      sha: ${{ steps.build.outputs.sha }}
    steps:
      - name: build candidate from fresh main
        id: build
        run: |
          git merge origin/main
  admission-verdict:
    needs: [pick, build, admission]
    if: ${{ always() && needs.pick.outputs.found == 'true' }}
    runs-on: [self-hosted]
    steps:
      - run: |
          [ "${ADMISSION_RESULT}" == "success" ] || exit 1
  publish:
    runs-on: [self-hosted]
    steps:
      - name: fast-forward main to this candidate
        run: |
          set -euo pipefail
          git push origin HEAD:main
      - name: delete deliver/<PACK>
        run: |
          git push origin --delete "$B"
  finish:
    runs-on: [self-hosted]
    steps:
      - name: result, red record, next dispatcher run
        run: |
          echo done
YML;

	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-dispcopy-' . bin2hex(random_bytes(4));
		mkdir($this->dir, 0700);
		file_put_contents($this->dir . '/ref.yml', self::REF);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/** @return array{0:int,1:string,2:string} */
	private function gate(string $copy): array
	{
		file_put_contents($this->dir . '/copy.yml', $copy);
		return CommandRunner::run(new Command(), [ '--reference', $this->dir . '/ref.yml', $this->dir . '/copy.yml' ]);
	}

	private function mutate(string $old, string $new): string
	{
		self::assertStringContainsString($old, self::REF, 'the mutation is not applicable: the reference lacks the fragment');
		return str_replace($old, $new, self::REF);
	}

	public function testAnIdenticalCopyPasses(): void
	{
		[ $rc, $out ] = $this->gate(self::REF);
		self::assertSame(0, $rc);
		self::assertStringContainsString('match the reference', $out);
	}

	public function testAllowedDifferencesAreNotDrift(): void
	{
		$text = str_replace("  finish:\n", "  oracle:\n    runs-on: [self-hosted]\n    steps:\n      - run: echo oracle\n\n  finish:\n", self::REF);
		$text = str_replace("          set -euo pipefail\n", "          set -euo pipefail\n          " . self::BASE . "\n", $text);
		$text = str_replace("  contents: write\n", "  contents: write\n  issues: write\n", $text);
		$text = str_replace('      - name: delete deliver/<PACK>', "      - name: extra step\n        run: |\n          echo extra\n      - name: delete deliver/<PACK>", $text);
		$text = str_replace("      sha: \${{ steps.build.outputs.sha }}\n", "      sha: \${{ steps.build.outputs.sha }}\n      baseline: \${{ steps.build.outputs.baseline }}\n", $text);
		self::assertSame(0, $this->gate($text)[0]);
	}

	public function testAChangedStepLineIsDriftWithADiff(): void
	{
		[ $rc, $out ] = $this->gate($this->mutate('git fetch -q --prune origin main', 'git fetch -q origin main'));
		self::assertSame(1, $rc);
		self::assertStringContainsString('DRIFT: step pick differs from the reference:', $out);
		self::assertStringContainsString('  -          git fetch -q --prune origin main', $out);
		self::assertStringContainsString('  +          git fetch -q origin main', $out);
		self::assertStringContainsString('  @@ -', $out);
	}

	public function testAMissingStepIsDrift(): void
	{
		[ $rc, $out ] = $this->gate($this->mutate("\n      - name: result, red record, next dispatcher run\n        run: |\n          echo done", ''));
		self::assertSame(1, $rc);
		self::assertStringContainsString('DRIFT: the copy lacks step finish', $out);
	}

	public function testHeaderTopBlocksAndPermissionsAreCompared(): void
	{
		self::assertStringContainsString('header of job pick', $this->gate($this->mutate('timeout-minutes: 5', 'timeout-minutes: 6'))[1]);
		self::assertStringContainsString('block on:', $this->gate($this->mutate("deliver/**'", "other/**'"))[1]);
		self::assertStringContainsString('block concurrency:', $this->gate($this->mutate('group: admission', 'group: x'))[1]);
		self::assertStringContainsString('DRIFT: permissions:', $this->gate($this->mutate("  contents: write\n", "  contents: write\n  actions: write\n"))[1]);
	}

	public function testAnUnknownJobAndABrokenVerdictAreDrift(): void
	{
		self::assertStringContainsString("job set: extra ['evil']", $this->gate(self::REF . "\n  evil:\n    runs-on: x\n")[1]);
		self::assertStringContainsString('does not check the result of admission', $this->gate($this->mutate('|| exit 1', '|| exit 0'))[1]);
		self::assertStringContainsString('does not check the result of admission', $this->gate($this->mutate('needs: [pick, build, admission]', 'needs: [pick]'))[1]);
		self::assertStringContainsString('no job admission-verdict', $this->gate($this->mutate('  admission-verdict:', '  verdict-x:'))[1]);
	}

	public function testTheVerdictBlockEndsAtTheNextJobEvenWithAHyphenInItsName(): void
	{
		$text = $this->mutate("  publish:\n", "  post-check:\n    runs-on: x\n    steps:\n      - run: exit 1\n  publish:\n");
		$text = str_replace('|| exit 1', '|| true', $text);
		self::assertStringContainsString('does not check the result of admission', $this->gate($text)[1]);
	}

	public function testAnyBaseLineExceptTheLiteralOneIsDrift(): void
	{
		$ok = str_replace("          set -euo pipefail\n", "          set -euo pipefail\n          " . self::BASE . "\n", self::REF);
		self::assertSame(0, $this->gate($ok)[0]);
		$bad = str_replace("          set -euo pipefail\n", "          set -euo pipefail\n          echo \"base=abc\" >> \"\$GITHUB_OUTPUT\"\n", self::REF);
		[ $rc, $out ] = $this->gate($bad);
		self::assertSame(1, $rc);
		self::assertStringContainsString('the base= line in step publish-ff is not in the allowed literal form', $out);
	}

	public function testRefusals(): void
	{
		self::assertSame(2, CommandRunner::run(new Command(), [ '--reference', $this->dir . '/ref.yml', $this->dir . '/none.yml' ])[0]);
		self::assertSame(2, CommandRunner::run(new Command(), [ '--reference', $this->dir . '/none.yml', $this->dir . '/ref.yml' ])[0]);
		file_put_contents($this->dir . '/emptyref.yml', "name: x\n");
		[ $rc, , $err ] = CommandRunner::run(new Command(), [ '--reference', $this->dir . '/emptyref.yml', $this->dir . '/ref.yml' ]);
		self::assertSame(2, $rc);
		self::assertStringContainsString('is not in the reference', $err);
	}
}

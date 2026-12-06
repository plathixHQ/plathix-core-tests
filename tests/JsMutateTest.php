<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Support\CoreBin;
use Plathix\DevBin\Support\Process;

/**
 * `js-mutate` and `js-mutate-canary` of core-bin, run as external programs on a fixture product that is NOT the Free plugin
 * (its code lives in `web/js`, not `resources/js`): whatever the tools know about a product comes from its profile and its root.
 * The product borrows the real jest, babel and webpack of the plugin checkout (PLX_FREE_ROOT, `node_modules` linked), so the
 * mutator runs against a real test runner, never a stub.
 *
 * The diversions (D-ENG4..D-ENG7, D-ENG11) copy core-bin, remove one key block and run the same scenario: the scenario must
 * notice — otherwise the test would pass with the block gone.
 */
final class JsMutateTest extends TestCase
{
	private const DENSE = "import { big } from '../calc.js';\nit( 'above', () => { expect( big( 11 ) ).toBe( true ); } );\nit( 'edge', () => { expect( big( 10 ) ).toBe( false ); } );\nit( 'below', () => { expect( big( 9 ) ).toBe( false ); } );\n";

	private const WEAK = "import { big } from '../calc.js';\nit( 'runs', () => { expect( () => big( 11 ) ).not.toThrow(); } );\n";

	private const CALC = "export function big( v ) {\n\treturn v > 10;\n}\n";

	private static string $work;
	private static string $product;
	private static string $free;

	public static function setUpBeforeClass(): void
	{
		$env        = getenv('PLX_FREE_ROOT');
		self::$free = is_string($env) && $env !== '' ? $env : dirname(__DIR__, 2) . '/Free';
		if (! is_file(self::$free . '/node_modules/.bin/jest') || ! is_file(self::$free . '/package.json')) {
			self::markTestSkipped('the plugin checkout with node_modules (jest, babel, webpack) is missing: PLX_FREE_ROOT — cannot run the mutator');
		}
		self::$work    = sys_get_temp_dir() . '/plx-test-jsmutate-' . bin2hex(random_bytes(4));
		self::$product = self::$work . '/product';
		foreach ([ 'bin', 'web/js/__tests__' ] as $dir) {
			mkdir(self::$product . '/' . $dir, 0700, true);
		}
		symlink(self::$free . '/node_modules', self::$product . '/node_modules');
		file_put_contents(self::$product . '/package.json', '{"name":"fixture","version":"1.0.0","private":true}');
		file_put_contents(self::$product . '/babel.config.js', "module.exports = { presets: [ require.resolve( '@wordpress/babel-preset-default' ) ] };\n");
		file_put_contents(self::$product . '/jest.config.js', "module.exports = require( '@wordpress/jest-preset-default' );\n");
		file_put_contents(self::$product . '/webpack.config.js', "const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );\nmodule.exports = { ...defaultConfig, entry: { main: './web/js/main.js' } };\n");
		file_put_contents(self::$product . '/web/js/main.js', "export function double( v ) {\n\treturn v * 2;\n}\n");
		file_put_contents(self::$product . '/web/js/__tests__/main.test.js', "import { double } from '../main.js';\nit( 'doubles', () => { expect( double( 2 ) ).toBe( 4 ); } );\n");
		self::profile([ 'js_runtime_roots' => [ 'web/js' ], 'js_canary_dir' => 'web/js/zz-canary' ]);
	}

	public static function tearDownAfterClass(): void
	{
		if (isset(self::$work)) {
			TempTree::remove(self::$work);
		}
	}

	protected function setUp(): void
	{
		foreach ([ 'calc.js', 'empty.js', 'crash.js', 'uncaught.js', 'cap.js' ] as $file) {
			@unlink(self::$product . '/web/js/' . $file);
			@unlink(self::$product . '/web/js/__tests__/' . str_replace('.js', '.test.js', $file));
		}
		self::profile([ 'js_runtime_roots' => [ 'web/js' ], 'js_canary_dir' => 'web/js/zz-canary' ]);
	}

	/** @param array<string,mixed> $mutation */
	private static function profile(array $mutation): void
	{
		file_put_contents(self::$product . '/bin/product-profile.json', (string) json_encode([ 'mutation' => $mutation ]));
	}

	private function put(string $rel, string $text): void
	{
		file_put_contents(self::$product . '/web/js/' . $rel, $text);
	}

	/**
	 * @param  list<string>         $args
	 * @param  array<string,string> $env
	 * @return array{0:int,1:string,2:?array<string,mixed>} exit code, output, the machine-readable report
	 */
	private function mutate(array $args, array $env = [], ?string $script = null, ?string $cwd = null): array
	{
		$script ??= CoreBin::script('js-mutate', self::$product);
		$r        = Process::run([ 'node', $script, ...$args ], $cwd ?? sys_get_temp_dir(), array_merge([ 'PLATHIX_PRODUCT_ROOT' => self::$product ], $env));
		$report   = null;
		foreach (array_reverse(explode("\n", $r['output'])) as $line) {
			if (str_starts_with($line, 'js-mutate-report: ')) {
				$decoded = json_decode(substr($line, strlen('js-mutate-report: ')), true);
				$report  = is_array($decoded) ? $decoded : null;
				break;
			}
		}
		return [ $r['code'], $r['output'], $report ];
	}

	public function testCanaryIsGreenOnAProductThatIsNotFree(): void
	{
		$r = Process::run([ 'node', CoreBin::script('js-mutate-canary', self::$product) ], sys_get_temp_dir(), [ 'PLATHIX_PRODUCT_ROOT' => self::$product ]);
		self::assertSame(0, $r['code'], substr($r['output'], -1500));
		self::assertStringNotContainsString('FAIL', $r['output']);
		self::assertStringContainsString('the mutated set includes web/js/**', $r['output'], 'the directories come from the profile of the product');
	}

	public function testDenseTestsCatchEveryMutantAndWeakOnesLeaveSurvivors(): void
	{
		$this->put('calc.js', self::CALC);
		$this->put('__tests__/calc.test.js', self::DENSE);
		[ $rc, $out, $report ] = $this->mutate([ '--all', '--files', 'web/js/calc.js', '--mode', 'block' ]);
		self::assertSame(0, $rc, $out);
		self::assertNotNull($report);
		self::assertGreaterThan(0, $report['total']);
		self::assertSame($report['total'], $report['caught']);

		$this->put('__tests__/calc.test.js', self::WEAK);
		[ $rc, $out, $report ] = $this->mutate([ '--all', '--files', 'web/js/calc.js', '--mode', 'block' ]);
		self::assertSame(1, $rc, 'a survivor is red in block mode: ' . $out);
		self::assertGreaterThan(0, $report['survived'] ?? 0);
		[ $rc ] = $this->mutate([ '--all', '--files', 'web/js/calc.js', '--mode', 'report' ]);
		self::assertSame(0, $rc, 'report mode does not fail the step on a survivor');
	}

	public function testBaseModeMutatesOnlyTheChangedLines(): void
	{
		$this->put('calc.js', "export function big( v ) {\n\treturn v > 10;\n}\n\nexport function small( v ) {\n\treturn v < 5;\n}\n");
		$this->put('__tests__/calc.test.js', "import { big, small } from '../calc.js';\nit( 'runs', () => { expect( () => [ big( 1 ), small( 1 ) ] ).not.toThrow(); } );\n");
		$git = static fn (string ...$a): array => Process::run(array_values([ 'git', '-c', 'user.name=t', '-c', 'user.email=t@t', ...$a ]), self::$product);
		@TempTree::remove(self::$product . '/.git');
		$git('init', '-q', '.');
		$git('add', '-A');
		$git('commit', '-q', '-m', 'base');
		$this->put('calc.js', "export function big( v ) {\n\treturn v > 10;\n}\n\nexport function small( v ) {\n\treturn v < 6;\n}\n");
		$git('add', '-A');
		$git('commit', '-q', '-m', 'change one line');
		[ $rc, $out ] = $this->mutate([ '--base', 'HEAD~1', '--files', 'web/js/calc.js', '--mode', 'block' ]);
		self::assertSame(1, $rc, $out);
		self::assertStringContainsString('web/js/calc.js:6', $out, 'the changed line is mutated');
		self::assertStringNotContainsString('web/js/calc.js:2', $out, 'a line that did not change is not');
		TempTree::remove(self::$product . '/.git');
	}

	public function testAnEmptySetOfMutantsIsExitTwoNotSuccess(): void
	{
		$this->put('empty.js', "export const x = 1;\n");
		$this->put('__tests__/empty.test.js', "import { x } from '../empty.js';\nit( 'x', () => { expect( x ).toBe( 1 ); } );\n");
		[ $rc, $out ] = $this->mutate([ '--all', '--files', 'web/js/empty.js' ]);
		self::assertSame(2, $rc, $out);
	}

	public function testJestDyingOnAMutantIsExitTwoNotCaught(): void
	{
		$this->put('crash.js', "export function seven() {\n\treturn 7;\n}\n");
		$this->put('__tests__/crash.test.js', "import { seven } from '../crash.js';\nif ( seven() !== 7 ) {\n\tprocess.exit( 9 );\n}\nit( 'seven', () => { expect( seven() ).toBe( 7 ); } );\n");
		[ $rc, $out, $report ] = $this->mutate([ '--all', '--kind', 'return-undefined', '--files', 'web/js/crash.js' ]);
		self::assertSame(2, $rc, $out);
		self::assertSame(1, $report['crashed'] ?? null);
		self::assertSame(0, $report['caught'] ?? null);
	}

	private function uncaughtScenario(): void
	{
		$this->put('uncaught.js', "export function seven() {\n\treturn 7;\n}\n");
		$this->put('__tests__/uncaught.test.js', "import { seven } from '../uncaught.js';\nafterAll( () => {\n\tif ( seven() !== 7 ) {\n\t\tPromise.reject( new TypeError( 'late' ) );\n\t}\n} );\nit( 'seven is a number', () => { expect( typeof seven() ).toBe( 'number' ); } );\n");
	}

	public function testAnUncaughtProductErrorOnAMutantIsCaughtAndCountedSeparately(): void
	{
		$this->uncaughtScenario();
		[ $rc, $out, $report ] = $this->mutate([ '--all', '--kind', 'return-undefined', '--files', 'web/js/uncaught.js' ]);
		self::assertSame(0, $rc, $out);
		self::assertSame(1, $report['uncaught'] ?? null);
		self::assertSame(0, $report['crashed'] ?? null);
	}

	public function testItRunsFromAnotherDirectoryAndRefusesWithoutARoot(): void
	{
		$this->put('calc.js', self::CALC);
		$this->put('__tests__/calc.test.js', self::DENSE);
		[ $rc, $out ] = $this->mutate([ '--all', '--files', 'web/js/calc.js' ], [], null, sys_get_temp_dir());
		self::assertSame(0, $rc, 'the root comes from PLATHIX_PRODUCT_ROOT, not from the working directory or the place of the package: ' . $out);

		$r = Process::run([ 'node', CoreBin::script('js-mutate', self::$product), '--all', '--files', 'web/js/calc.js' ], sys_get_temp_dir(), [ 'PLATHIX_PRODUCT_ROOT' => self::$work . '/no-such-product' ]);
		self::assertSame(2, $r['code'], 'a root without jest is a refusal, not a green run: ' . $r['output']);
		self::assertStringContainsString('jest is missing', $r['output']);
	}

	public function testAProfileWithoutTheMutationKeyIsRefused(): void
	{
		file_put_contents(self::$product . '/bin/product-profile.json', '{"version_constant":"X"}');
		$r = Process::run([ 'node', CoreBin::script('js-mutate-canary', self::$product) ], sys_get_temp_dir(), [ 'PLATHIX_PRODUCT_ROOT' => self::$product ]);
		self::assertSame(2, $r['code'], $r['output']);
		self::assertStringContainsString('mutation.js_runtime_roots', $r['output']);
	}

	private function capScenario(): void
	{
		$this->put('cap.js', "export function one() {\n\treturn 1;\n}\n");
		$this->put('__tests__/cap.test.js', "import { one } from '../cap.js';\nit( 'records its limits', () => {\n\tconst { execSync } = require( 'child_process' );\n\trequire( 'fs' ).writeFileSync( process.env.CAP_OUT, JSON.stringify( { ulimit: execSync( 'ulimit -v', { shell: '/bin/sh' } ).toString().trim(), node: process.env.NODE_OPTIONS || '' } ) );\n\texpect( one() ).toBe( 1 );\n} );\n");
	}

	/**
	 * @param  array<string,string> $env
	 * @return array<string,mixed>|null
	 */
	private function limitsSeenByJest(string $script, array $env = []): ?array
	{
		$this->capScenario();
		$out = self::$work . '/cap.json';
		@unlink($out);
		$this->mutate([ '--all', '--kind', 'return-undefined', '--files', 'web/js/cap.js' ], array_merge([ 'CAP_OUT' => $out, 'PLX_MUTATE_MEMORY_KB' => '6291456' ], $env), $script);
		$data = is_file($out) ? json_decode((string) file_get_contents($out), true) : null;
		return is_array($data) ? $data : null;
	}

	public function testTheMutatorNeverRunsWithoutTheMemoryLimit(): void
	{
		$seen = $this->limitsSeenByJest(CoreBin::script('js-mutate', self::$product));
		self::assertSame('6291456', $seen['ulimit'] ?? null, 'jest runs under the virtual-memory cap');
		self::assertStringContainsString('--max-old-space-size=2048', (string) ($seen['node'] ?? ''), 'and under the old-space cap');
		[ $rc, $out ] = $this->mutate([ '--all', '--files', 'web/js/cap.js' ], [ 'PLX_MUTATE_MEMORY_KB' => 'lots' ]);
		self::assertSame(2, $rc, 'a cap that is not a number is refused, not ignored: ' . $out);
	}

	public function testTheEnvironmentCannotSwitchTheMemoryLimitOff(): void
	{
		$seen = $this->limitsSeenByJest(CoreBin::script('js-mutate', self::$product), [ 'PLX_MUTATE_LIMITED' => '1' ]);
		self::assertNotNull($seen, 'jest did not run');
		self::assertSame('6291456', $seen['ulimit'] ?? null, 'a marker in the environment does not make an uncapped process capped');
	}

	public function testFailuresOfTheRunAreExitTwo(): void
	{
		$this->put('calc.js', self::CALC);
		$this->put('__tests__/calc.test.js', self::DENSE);
		[ $rc, $out ] = $this->mutate([ '--all', '--kind', 'no-such-kind', '--files', 'web/js/calc.js' ]);
		self::assertSame(2, $rc, 'an unknown mutation kind: ' . $out);
		[ $rc, $out ] = $this->mutate([ '--all', '--files', 'web/js/no-such-file.js' ]);
		self::assertSame(2, $rc, 'a missing file: ' . $out);
		$this->put('__tests__/calc.test.js', "import { big } from '../calc.js';\nit( 'red on its own', () => { expect( big( 1 ) ).toBe( true ); } );\n");
		[ $rc, $out ] = $this->mutate([ '--all', '--files', 'web/js/calc.js' ]);
		self::assertSame(2, $rc, 'a red baseline proves nothing: ' . $out);
		[ $rc, $out ] = $this->mutate([ '--files', 'web/js/calc.js' ]);
		self::assertSame(2, $rc, 'neither --base nor --all: ' . $out);
	}

	/**
	 * The signal reaches the process that does the work (the wrapper forwards it), and the work ends with the file restored.
	 * The mutator handles a signal between mutants, not in the middle of a jest run (the run is synchronous), so the end comes
	 * after the current mutant at the latest — bounded by --timeout.
	 */
	public function testStoppingTheMutatorRestoresTheMutatedFile(): void
	{
		$original = "export function seven() {\n\treturn 7;\n}\n";
		$this->put('uncaught.js', $original);
		$this->put('__tests__/uncaught.test.js', "import { seven } from '../uncaught.js';\nit( 'seven', () => {\n\tif ( seven() === undefined ) {\n\t\tconst end = Date.now() + 60000;\n\t\twhile ( Date.now() < end ) {}\n\t}\n\texpect( typeof seven() ).toBe( 'number' );\n} );\n");
		$proc = proc_open([ 'node', CoreBin::script('js-mutate', self::$product), '--all', '--kind', 'return-undefined', '--files', 'web/js/uncaught.js', '--timeout', '5' ], [ 0 => [ 'file', '/dev/null', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, sys_get_temp_dir(), array_merge(getenv(), [ 'PLATHIX_PRODUCT_ROOT' => self::$product ]));
		self::assertIsResource($proc);
		$file     = self::$product . '/web/js/uncaught.js';
		$deadline = microtime(true) + 90;
		while (microtime(true) < $deadline && ! str_contains((string) file_get_contents($file), 'return undefined')) {
			usleep(100000);
		}
		self::assertStringContainsString('return undefined', (string) file_get_contents($file), 'the mutant was never written: the scenario is broken');
		$pid = (int) proc_get_status($proc)['pid'];
		posix_kill($pid, SIGTERM);
		$deadline = microtime(true) + 60;
		do {
			usleep(200000);
			$status = proc_get_status($proc);
		} while ($status['running'] && microtime(true) < $deadline);
		self::assertFalse($status['running'], 'the wrapper must end when it is stopped');
		self::assertSame($original, (string) file_get_contents($file), 'the mutated file is put back when the mutator is stopped');
		proc_close($proc);
	}

	/**
	 * A copy of core-bin with one block removed: $pattern → $replacement in $file.
	 */
	private function diverted(string $file, string $pattern, string $replacement): string
	{
		$bin  = dirname(CoreBin::script('js-mutate', self::$product), 2);
		$copy = self::$work . '/core-bin-' . bin2hex(random_bytes(3));
		mkdir($copy, 0700, true);
		self::assertSame(0, Process::run([ 'cp', '-r', $bin . '/bin', $bin . '/src', $bin . '/package.json', $copy . '/' ])['code']);
		$text    = (string) file_get_contents($copy . '/' . $file);
		$changed = preg_replace($pattern, $replacement, $text, -1, $count);
		self::assertSame(1, $count, "TEST BROKEN: the diversion in {$file} was not applied");
		file_put_contents($copy . '/' . $file, (string) $changed);
		return $copy;
	}

	public function testDiversionEmptySetIsNotExitTwoIsNoticed(): void
	{
		$copy = $this->diverted('src/js-mutate/verdict.js', '/if \(expectNonEmpty && report\.total === 0\) \{/', 'if (false) {');
		$this->put('empty.js', "export const x = 1;\n");
		$this->put('__tests__/empty.test.js', "import { x } from '../empty.js';\nit( 'x', () => { expect( x ).toBe( 1 ); } );\n");
		[ $rc ] = $this->mutate([ '--all', '--files', 'web/js/empty.js' ], [], $copy . '/bin/js-mutate.js');
		self::assertSame(0, $rc, 'without the refusal an empty set is green — D-ENG4: testAnEmptySetOfMutantsIsExitTwoNotSuccess turns red on it');
	}

	public function testDiversionUncaughtIsCrashIsNoticed(): void
	{
		$copy = $this->diverted('src/js-mutate/js-mutate.js', "/return 'uncaught';/", "return 'tool';");
		$this->uncaughtScenario();
		[ $rc ] = $this->mutate([ '--all', '--kind', 'return-undefined', '--files', 'web/js/uncaught.js' ], [], $copy . '/bin/js-mutate.js');
		self::assertSame(2, $rc, 'without telling "uncaught" from "crashed" the scenario is a tool failure — D-ENG5: testAnUncaughtProductErrorOnAMutantIsCaughtAndCountedSeparately turns red on it');
	}

	public function testDiversionHardCodedRootIsNoticed(): void
	{
		$copy = $this->diverted('src/lib/product-root.js', '/return process\.env\.PLATHIX_PRODUCT_ROOT \? path\.resolve\(process\.env\.PLATHIX_PRODUCT_ROOT\) : process\.cwd\(\);/', "return path.resolve(__dirname, '..', '..');");
		$this->put('calc.js', self::CALC);
		$this->put('__tests__/calc.test.js', self::DENSE);
		[ $rc ] = $this->mutate([ '--all', '--files', 'web/js/calc.js' ], [], $copy . '/bin/js-mutate.js');
		self::assertSame(2, $rc, 'a root taken from the place of the package finds no product — D-ENG6: testItRunsFromAnotherDirectoryAndRefusesWithoutARoot turns red on it');
	}

	public function testDiversionBrokenCommandTurnsTheCanaryRed(): void
	{
		$copy = $this->diverted('bin/js-mutate.js', "/require\('\.\.\/src\/js-mutate\/js-mutate\.js'\)\.main\(\);/", 'process.exit(0);');
		$r    = Process::run([ 'node', $copy . '/bin/js-mutate-canary.js' ], sys_get_temp_dir(), [ 'PLATHIX_PRODUCT_ROOT' => self::$product ]);
		self::assertNotSame(0, $r['code'], 'a mutator that does nothing must not pass the canary — D-ENG7');
		self::assertStringContainsString('FAIL', $r['output'], 'the canary names the failed check, it does not just stop');
	}

	public function testDiversionMemoryLimitRemovedIsNoticed(): void
	{
		$copy = $this->diverted('src/js-mutate/limit.js', '/if \(alreadyLimited\(Number\(kb\)\)\) \{/', 'if (true) {');
		$seen = $this->limitsSeenByJest($copy . '/bin/js-mutate.js');
		self::assertNotNull($seen, 'TEST BROKEN: jest did not run on the diverted copy');
		self::assertNotSame('6291456', $seen['ulimit'] ?? null, 'with the limit removed jest runs uncapped — D-ENG11: testTheMutatorNeverRunsWithoutTheMemoryLimit turns red on it');
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Support\Process;

/**
 * Mutation acceptance for `mutate-engine` (T10).
 *
 * The fixture engine has intentionally “extra” lines: a branch unused by any test and a parameter the tests do not
 * read must yield SURVIVED (code 1); a densely covered function must have all mutations CAUGHT (code 0). A dependency
 * failure, invalid arguments, and a red baseline yield code 2 (distinct from violation 1). Diversion D-MUT10 removes
 * “SURVIVED = violation” from a copy of the engine, and the test must notice. The Free root is PLX_FREE_ROOT or the
 * neighboring `Free` directory; without its vendor (php-parser, phpunit), the test is explicitly skipped.
 */
final class MutateEngineTest extends TestCase
{
	private const CALC = <<<'PHP'
<?php
namespace Fix\Core;

class Calc
{
	public function sign(int $n, bool $extra = false): string
	{
		if ($n < 0) {
			return 'neg';
		}
		if ($extra) {
			return 'extra';
		}
		return 'pos';
	}

	public function pair(int $a): array
	{
		return ['a' => $a, 'unused' => 1];
	}

	public function tight(int $a): int
	{
		return $a + 1;
	}
}

PHP;

	private const BOOTSTRAP = <<<'PHP'
<?php
spl_autoload_register(static function (string $c): void {
	if (str_starts_with($c, 'Fix\\')) {
		require __DIR__ . '/../src/' . str_replace('\\', '/', substr($c, 4)) . '.php';
	}
});

PHP;

	private const CALC_TEST = <<<'PHP'
<?php
use Fix\Core\Calc;
use PHPUnit\Framework\TestCase;

final class CalcTest extends TestCase
{
	public function testSign(): void
	{
		$c = new Calc();
		$this->assertSame('neg', $c->sign(-1));
		$this->assertSame('pos', $c->sign(1));
	}

	public function testPair(): void
	{
		$this->assertSame(2, (new Calc())->pair(2)['a']);
	}

	public function testTight(): void
	{
		$this->assertSame(4, (new Calc())->tight(3));
	}
}

PHP;

	private const PHPUNIT_XML = '<?xml version="1.0"?>' . "\n" . '<phpunit bootstrap="tests/bootstrap.php"><testsuites><testsuite name="fx"><directory>tests</directory></testsuite></testsuites></phpunit>' . "\n";

	private const FORMS = <<<'PHP'
<?php
namespace Fix\Core;

class Forms
{
	public function matchForm(int $x): string
	{
		return match ($x) {
			1 => 'a',
			2 => 'b',
			default => 'c',
		};
	}

	public function nullsafe(?object $o): ?string
	{
		return $o?->getName();
	}

	public function staticClosure(array $a): array
	{
		return array_map(static fn ($v) => $v ?: 0, $a);
	}

	public function nested(bool $a, bool $b): int
	{
		return $a ? ($b ? 1 : 2) : 3;
	}

	public function defaults(int $a = 5, ?string $s = null, array $arr = []): int
	{
		return $a + count($arr) + strlen((string) $s);
	}

	public function arrays(): array
	{
		return ['a' => 1, 'b' => ['c' => 2], 3];
	}

	public function braceless(int $x): int
	{
		if ($x > 0) return 1;
		return 2;
	}

	public function other(int $x): int
	{
		switch ($x) {
			case 1:
				return 10;
			default:
				return 20;
		}
	}

	public function shortCircuit(bool $a, bool $b): bool
	{
		return $a && $b;
	}

	public function coalesceAssign(array $o): int
	{
		$o['k'] ??= 7;
		return $o['k'];
	}
}

PHP;

	private const FORMS_TEST = <<<'PHP'
<?php
use Fix\Core\Forms;
use PHPUnit\Framework\TestCase;
final class FormsTest extends TestCase
{
 public function testAll(): void
 {
  $f = new Forms();
  $this->assertSame("a", $f->matchForm(1));
  $this->assertSame("b", $f->matchForm(2));
  $this->assertSame("c", $f->matchForm(3));
  $this->assertSame(1, $f->nested(true, true));
  $this->assertSame(2, $f->nested(true, false));
  $this->assertSame(3, $f->nested(false, true));
  $this->assertSame(1, $f->braceless(1));
  $this->assertSame(2, $f->braceless(0));
  $this->assertSame(10, $f->defaults(5, "abc", [1, 2]));
  $this->assertSame(1, $f->arrays()["a"]);
  $this->assertSame([1, 2], $f->staticClosure([1, 2]));
  $this->assertSame(10, $f->other(1));
  $this->assertTrue($f->shortCircuit(true, true));
  $this->assertFalse($f->shortCircuit(true, false));
  $this->assertSame(7, $f->coalesceAssign([]));
  $this->assertSame(3, $f->coalesceAssign(["k" => 3]));
  $this->assertSame("n", $f->nullsafe(new class { public function getName(): string { return "n"; } }));
  $this->assertNull($f->nullsafe(null));
 }
}

PHP;

	/**
	 * The wiring of an engine (`Engine`) to a set (`Slot`): each method next to its needed call carries one extra call, assignment
	 * or instance with a foreign set that no test notices — the three forms of an explicit call with a foreign value.
	 */
	private const SLOT = <<<'PHP'
<?php
namespace Fix\Core;

final class Slot
{
	public function __construct(public string $name)
	{
	}
}

PHP;

	private const ENGINE = <<<'PHP'
<?php
namespace Fix\Core;

final class Engine
{
	/** @var list<string> */
	public static array $log = [];

	public function __construct(private Slot $slot)
	{
	}

	public function touch(): void
	{
		self::$log[] = $this->slot->name;
	}

	public function name(): string
	{
		return $this->slot->name;
	}
}

PHP;

	private const WIRING = <<<'PHP'
<?php
namespace Fix\Core;

final class Wiring
{
	public ?Engine $extra = null;

	public function stmtLoose(): string
	{
		$e = new Engine(new Slot('own'));
		(new Engine(new Slot('other')))->touch();
		return $e->name();
	}

	/** @return list<string> */
	public function stmtNeeded(): array
	{
		Engine::$log = [];
		(new Engine(new Slot('own')))->touch();
		return Engine::$log;
	}

	public function assignLoose(): string
	{
		$own   = new Engine(new Slot('own'));
		$other = new Engine(new Slot('other'));
		$other->touch();
		return $own->name();
	}

	public function paramLoose(): string
	{
		return $this->first(new Slot('own'), new Slot('other'));
	}

	public function paramNeeded(): string
	{
		return $this->first(new Slot('other'));
	}

	private function first(Slot ...$slots): string
	{
		$engines = [];
		foreach ($slots as $s) {
			$engines[] = new Engine($s);
		}
		return $engines[0]->name();
	}
}

PHP;

	private const WIRING_TEST = <<<'PHP'
<?php
use Fix\Core\Wiring;
use PHPUnit\Framework\TestCase;
final class WiringTest extends TestCase
{
	public function testWiring(): void
	{
		$w = new Wiring();
		$this->assertSame('own', $w->stmtLoose());
		$this->assertSame(['own'], $w->stmtNeeded());
		$this->assertSame('own', $w->assignLoose());
		$this->assertSame('own', $w->paramLoose());
		$this->assertSame('other', $w->paramNeeded());
	}
}

PHP;

	private const OWN_SLOT = "Fix\\Core\\Slot=new \\Fix\\Core\\Slot('own')";

	private const KNOWN_RED = "<?php\nuse PHPUnit\\Framework\\TestCase;\nfinal class KnownRedTest extends TestCase { public function testKnownRed(): void { \$this->fail(\"known red\"); } }\n";

	private static string $work;
	private static string $fx;
	private static string $free;
	private static string $testCmd;

	public static function setUpBeforeClass(): void
	{
		$env        = getenv('PLX_FREE_ROOT');
		self::$free = is_string($env) && $env !== '' ? $env : dirname(__DIR__, 2) . '/Free';
		if (! is_file(self::$free . '/vendor/autoload.php') || ! is_file(self::$free . '/vendor/bin/phpunit')) {
			self::markTestSkipped('Free vendor/ missing (php-parser, phpunit) — not a plugin context; cannot run test');
		}
		self::$work = sys_get_temp_dir() . '/plx-test-mutate-' . bin2hex(random_bytes(4));
		self::$fx   = self::$work . '/fx';
		foreach ([ 'src/Core', 'tests', 'vendor' ] as $dir) {
			mkdir(self::$fx . '/' . $dir, 0700, true);
		}
		file_put_contents(self::$fx . '/vendor/autoload.php', "<?php\nrequire '" . self::$free . "/vendor/autoload.php';\n");
		file_put_contents(self::$fx . '/src/Core/Calc.php', self::CALC);
		file_put_contents(self::$fx . '/tests/CalcTest.php', self::CALC_TEST);
		file_put_contents(self::$fx . '/phpunit.xml', self::PHPUNIT_XML);
		self::$testCmd = 'php ' . self::$free . '/vendor/bin/phpunit -c phpunit.xml';
	}

	public static function tearDownAfterClass(): void
	{
		if (isset(self::$work)) {
			TempTree::remove(self::$work);
		}
	}

	protected function setUp(): void
	{
		file_put_contents(self::$fx . '/tests/bootstrap.php', self::BOOTSTRAP);
		foreach ([ 'tests/OtherTest.php', 'tests/Other2Test.php', 'tests/KnownRedTest.php', 'tests/FormsTest.php', 'src/Core/Forms.php', 'src/Core/Skip.php', 'tests/WiringTest.php', 'src/Core/Wiring.php', 'src/Core/Slot.php', 'src/Core/Engine.php' ] as $extra) {
			if (is_file(self::$fx . '/' . $extra)) {
				unlink(self::$fx . '/' . $extra);
			}
		}
		if (is_dir(self::$fx . '/src/Blank')) {
			TempTree::remove(self::$fx . '/src/Blank');
		}
		foreach ([ 'src/Alt', 'src/Dev' ] as $dir) {
			if (is_dir(self::$fx . '/' . $dir)) {
				TempTree::remove(self::$fx . '/' . $dir);
			}
		}
		foreach ([ 'fixture.php', 'composer.json', 'bin/zip-profile.json' ] as $file) {
			if (is_file(self::$fx . '/' . $file)) {
				unlink(self::$fx . '/' . $file);
			}
		}
	}

	/** @return array{0:int,1:string} */
	private function engine(string $engine, string $root, string ...$args): array
	{
		return $this->engineEnv([], $engine, $root, ...$args);
	}

	/**
	 * @param  array<string,string> $env
	 * @return array{0:int,1:string}
	 */
	private function engineEnv(array $env, string $engine, string $root, string ...$args): array
	{
		$r = Process::run(array_values(array_merge([ 'php', $engine, $root ], $args)), null, $env);
		return [ $r['code'], $r['output'] ];
	}

	/** @return array{0:int,1:string} */
	private function engineHere(string ...$args): array
	{
		return $this->engine(dirname(__DIR__) . '/bin/mutate-engine', self::$fx, ...$args);
	}

	/** @return array{0:int,1:string} */
	private function proCalled(string ...$args): array
	{
		return $this->engineHere('--paths', 'src/Core', '--test-cmd', self::$testCmd, '--timeout', '60', '--scope', 'pro-called', '--functions', self::$work . '/fns.txt', ...$args);
	}

	/**
	 * @param  array<string,string> $env
	 * @return array{0:int,1:string}
	 */
	private function proCalledEnv(array $env, string ...$args): array
	{
		return $this->engineEnv($env, dirname(__DIR__) . '/bin/mutate-engine', self::$fx, '--paths', 'src/Core', '--test-cmd', self::$testCmd, '--timeout', '60', '--scope', 'pro-called', '--functions', self::$work . '/fns.txt', ...$args);
	}

	/**
	 * A directory with a `php` that fails every `php -l` (the mutants do not build: INVALID) and passes everything else to the real PHP.
	 * Put in front of PATH it gives an INVALID mutant without relying on a real syntax error in the engine's output.
	 */
	private function failingLintPath(): string
	{
		$dir = self::$work . '/fakephp';
		if (! is_dir($dir)) {
			mkdir($dir, 0700, true);
		}
		$bin = var_export(PHP_BINARY, true);
		file_put_contents($dir . '/php', "#!" . PHP_BINARY . "\n<?php\nif (( \$argv[1] ?? '' ) === '-l') {\n\tfwrite(STDERR, \"fake lint: parse error\\n\");\n\texit(255);\n}\n"
			. "passthru(implode(' ', array_map('escapeshellarg', array_merge([ {$bin} ], array_slice(\$argv, 1)))), \$rc);\nexit(\$rc);\n");
		chmod($dir . '/php', 0700);
		return $dir . ':' . getenv('PATH');
	}

	/**
	 * The engine whose one class is altered by $pattern → $replacement (the diversion). The altered class is loaded before the
	 * package autoloader, which provides the rest. Returns the launcher script of this mutant.
	 */
	private function mutantEngine(string $class, string $pattern, string $replacement): string
	{
		$text    = (string) file_get_contents(dirname(__DIR__) . '/src/MutateEngine/' . $class . '.php');
		$mutated = preg_replace($pattern, $replacement, $text, -1, $count);
		self::assertSame(1, $count, "TEST BROKEN: the diversion in {$class} was not applied");
		$mutantFile = self::$work . "/Mutant{$class}.php";
		file_put_contents($mutantFile, (string) $mutated);
		$launcher = self::$work . "/mutant-{$class}-engine.php";
		file_put_contents($launcher, "<?php\nrequire " . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ";\nrequire " . var_export($mutantFile, true) . ";\nexit((new \\Plathix\\DevBin\\MutateEngine\\Command())->run(array_slice(\$argv, 1), STDOUT, STDERR));\n");
		return $launcher;
	}

	private function fns(string ...$names): void
	{
		file_put_contents(self::$work . '/fns.txt', implode("\n", $names) . "\n");
	}

	/** @return list<list<string>> */
	private function tsv(string $name): array
	{
		$path = self::$work . '/' . $name;
		if (! is_file($path)) {
			return [];
		}
		return array_map(static fn (string $l): array => explode("\t", $l), array_values(array_filter(explode("\n", (string) file_get_contents($path)), static fn (string $l): bool => $l !== '')));
	}

	/** @param list<list<string>> $rows */
	private function text(array $rows): string
	{
		return implode("\n", array_map(static fn (array $r): string => implode("\t", $r), $rows));
	}

	/** @param list<list<string>> $rows */
	private function verdict(array $rows, string $func, string $kind, string $needle, string $result): bool
	{
		foreach ($rows as $r) {
			if (count($r) > 5 && str_contains($r[1], $func) && $r[2] === $kind && str_contains(implode("\t", $r), $needle) && $r[5] === $result) {
				return true;
			}
		}
		return false;
	}

	public function testLooseLinesSurviveAndUsedOnesAreCaught(): void
	{
		$this->fns('Fix\Core\Calc::sign', 'Fix\Core\Calc::pair');
		[ $rc, $out ] = $this->proCalled('--out', self::$work . '/loose.tsv');
		self::assertSame(1, $rc, substr($out, 0, 1500));
		$text = $this->text($this->tsv('loose.tsv'));
		foreach ([ '/Calc::sign\tbranch\t.*SURVIVED/', '/Calc::sign\tparam\t.*SURVIVED/', '/Calc::pair\tfield\t.*unused.*SURVIVED/',
			'/Calc::sign\tbody\t.*CAUGHT/', '/Calc::pair\tbody\t.*CAUGHT/', "/Calc::pair\tfield\t.*'a'.*CAUGHT/" ] as $pattern) {
			self::assertMatchesRegularExpression($pattern, $text, 'missing row ' . $pattern);
		}
	}

	public function testOutputForAdmission(): void
	{
		$this->fns('Fix\Core\Calc::sign');
		$summary = self::$work . '/step-summary.md';
		file_put_contents($summary, '');
		$bin = dirname(__DIR__) . '/bin/mutate-engine';
		$base = [ '--paths', 'src/Core', '--test-cmd', self::$testCmd, '--timeout', '60', '--scope', 'pro-called', '--functions', self::$work . '/fns.txt' ];
		[ $rc, $out ] = $this->engineEnv([ 'GITHUB_STEP_SUMMARY' => $summary ], $bin, self::$fx, ...$base, ...[ '--json', self::$work . '/res.json' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('mutate-engine: RESULT rc=1 reason: ', $out);
		$data = json_decode((string) file_get_contents(self::$work . '/res.json'), true);
		self::assertIsArray($data);
		self::assertSame(1, $data['rc']);
		self::assertGreaterThanOrEqual(1, $data['survived']);
		self::assertSame($data['mutants'], $data['caught'] + $data['survived'] + $data['invalid']);
		self::assertArrayHasKey('minutes', $data);
		self::assertArrayHasKey('result', $data['rows'][0]);
		$text = (string) file_get_contents($summary);
		foreach ([ '### T10 mutation acceptance: RED', '**Surviving mutations**', 'Calc::sign' ] as $needle) {
			self::assertStringContainsString($needle, $text);
		}
		file_put_contents($summary, '');
		[ $rc, $out ] = $this->engineEnv([ 'GITHUB_STEP_SUMMARY' => $summary ], $bin, self::$fx, ...$base, ...[ '--mode', 'report' ]);
		self::assertSame(0, $rc);
		self::assertStringContainsString('mutate-engine: RESULT rc=0 reason: REPORT: ', $out);
		self::assertStringContainsString('REPORT (non-blocking)', (string) file_get_contents($summary));
		[ $rc, $out ] = $this->engineEnv([ 'GITHUB_STEP_SUMMARY' => $summary ], $bin, self::$fx, '--scope', 'pro-called');
		self::assertSame(2, $rc);
		self::assertStringContainsString('mutate-engine: RESULT rc=2 reason:', $out);
		self::assertSame(2, $this->engineHere('--scope', 'all', '--mode', 'bogus')[0]);
	}

	public function testClosedExclusionList(): void
	{
		$this->fns('Fix\Core\Calc::sign');
		$this->proCalled('--out', self::$work . '/loose.tsv');
		$rows   = $this->tsv('loose.tsv');
		$pick   = static function (string $kind) use ($rows): ?array {
			foreach ($rows as $r) {
				if (count($r) > 5 && str_ends_with($r[1], 'Calc::sign') && $r[2] === $kind && $r[5] === 'SURVIVED') {
					return $r;
				}
			}
			return null;
		};
		$branch = $pick('branch');
		$param  = $pick('param');
		self::assertTrue($branch !== null && $param !== null, 'no surviving rows in loose.tsv');
		$sign = 'Fix\\Core\\Calc::sign';
		$both = [
			[ 'function' => $sign, 'line' => (int) $branch[3], 'mutation' => 'branch', 'reason' => 'equivalent: branch unreachable', 'approved_by' => 'test' ],
			[ 'function' => $sign, 'line' => (int) $param[3], 'mutation' => 'param', 'detail' => $param[4], 'reason' => 'equivalent: default value matches', 'approved_by' => 'test' ],
		];
		file_put_contents(self::$work . '/ex-all.json', (string) json_encode($both));
		$summary = self::$work . '/ex-summary.md';
		file_put_contents($summary, '');
		[ $rc, $out ] = $this->engineEnv(
			[ 'GITHUB_STEP_SUMMARY' => $summary ],
			dirname(__DIR__) . '/bin/mutate-engine',
			self::$fx,
			'--paths', 'src/Core', '--test-cmd', self::$testCmd, '--timeout', '60', '--scope', 'pro-called', '--functions', self::$work . '/fns.txt',
			'--exclusions', self::$work . '/ex-all.json', '--json', self::$work . '/ex.json'
		);
		self::assertSame(0, $rc, substr($out, 0, 600));
		self::assertStringContainsString('excluded=2', $out);
		self::assertStringContainsString('excluded by closed list: 2', $out);
		$text = (string) file_get_contents($summary);
		self::assertStringContainsString('**Excluded by closed list**', $text);
		self::assertStringContainsString('equivalent: branch unreachable', $text);
		$data = json_decode((string) file_get_contents(self::$work . '/ex.json'), true);
		self::assertIsArray($data);
		self::assertSame([ 2, 0 ], [ $data['excluded'], $data['survived'] ]);
		file_put_contents(self::$work . '/ex-one.json', (string) json_encode([ $both[0] ]));
		self::assertSame(1, $this->proCalled('--exclusions', self::$work . '/ex-one.json')[0], 'a non-excluded survivor must make the result red');
		file_put_contents(self::$work . '/ex-stale.json', (string) json_encode([ [ 'function' => $sign, 'line' => 9999, 'mutation' => 'branch', 'reason' => 'equivalent', 'approved_by' => 'test' ] ]));
		[ $rc, $out ] = $this->proCalled('--exclusions', self::$work . '/ex-stale.json');
		self::assertSame(2, $rc);
		self::assertStringContainsString('is stale', $out);
		file_put_contents(self::$work . '/ex-noreason.json', (string) json_encode([ [ 'function' => $sign, 'line' => (int) $branch[3], 'mutation' => 'branch', 'approved_by' => 'test' ] ]));
		self::assertSame(2, $this->proCalled('--exclusions', self::$work . '/ex-noreason.json')[0]);
	}

	/**
	 * @return array{0:int,1:string,2:list<list<string>>} code, output and TSV rows of the wiring fixture's run
	 */
	private function wiring(string $engine, string ...$args): array
	{
		foreach ([ 'Slot' => self::SLOT, 'Engine' => self::ENGINE, 'Wiring' => self::WIRING ] as $class => $code) {
			file_put_contents(self::$fx . '/src/Core/' . $class . '.php', $code);
		}
		file_put_contents(self::$fx . '/tests/WiringTest.php', self::WIRING_TEST);
		$this->fns(...array_map(static fn (string $m): string => 'Fix\Core\Wiring::' . $m, [ 'stmtLoose', 'stmtNeeded', 'assignLoose', 'paramLoose', 'paramNeeded', 'first' ]));
		$tsv = self::$work . '/wiring-' . bin2hex(random_bytes(3)) . '.tsv';
		[ $rc, $out ] = $this->engine($engine, self::$fx, '--paths', 'src/Core', '--test-cmd', self::$testCmd, '--timeout', '60', '--scope', 'pro-called', '--functions', self::$work . '/fns.txt', '--out', $tsv, ...$args);
		return [ $rc, $out, $this->tsv(basename($tsv)) ];
	}

	/**
	 * An extra call, an extra assignment with its use and an extra instance in an argument — each next to a
	 * needed one, none noticed by a test — survive; the needed ones are caught; the own instance written in place is not mutated.
	 */
	public function testAnExtraCallAssignmentOrInstanceNextToANeededOneSurvives(): void
	{
		[ $rc, $out, $rows ] = $this->wiring(dirname(__DIR__) . '/bin/mutate-engine', '--own-instance', self::OWN_SLOT);
		self::assertSame(1, $rc, substr($out, 0, 1500));
		$text = $this->text($rows);
		foreach ([
			[ 'stmtLoose', 'call', "Slot('other')", 'SURVIVED' ],
			[ 'stmtNeeded', 'call', "Slot('own')", 'CAUGHT' ],
			[ 'assignLoose', 'assign', '$other removed with 1 use', 'SURVIVED' ],
			[ 'assignLoose', 'assign', '$own removed with 1 use', 'CAUGHT' ],
			[ 'paramLoose', 'own', "Slot('other')", 'SURVIVED' ],
			[ 'paramNeeded', 'own', "Slot('other')", 'CAUGHT' ],
			[ 'Wiring::first', 'assign', '$engines removed with 2 use', 'CAUGHT' ],
		] as [ $func, $kind, $needle, $result ]) {
			self::assertTrue($this->verdict($rows, $func, $kind, $needle, $result), "missing {$func} {$kind} {$needle} {$result}:\n{$text}");
		}
		self::assertDoesNotMatchRegularExpression("/\town\t[^\n]*Slot\('own'\)/", $text, 'the own instance written in place is not a mutation');
		[ , , $plain ] = $this->wiring(dirname(__DIR__) . '/bin/mutate-engine');
		self::assertDoesNotMatchRegularExpression('/\town\t/', $this->text($plain), 'without --own-instance there is no own mutation');
		self::assertTrue($this->verdict($plain, 'stmtLoose', 'call', "Slot('other')", 'SURVIVED'), 'call and assign do not depend on the option');

		$call = null;
		foreach ($rows as $r) {
			if (count($r) > 5 && str_ends_with($r[1], 'Wiring::stmtLoose') && $r[2] === 'call') {
				$call = $r;
			}
		}
		self::assertNotNull($call);
		file_put_contents(self::$work . '/ex-call.json', (string) json_encode([ [ 'function' => 'Fix\Core\Wiring::stmtLoose', 'line' => (int) $call[3], 'mutation' => 'call', 'reason' => 'test', 'approved_by' => 'test' ] ]));
		[ , $exOut ] = $this->wiring(dirname(__DIR__) . '/bin/mutate-engine', '--own-instance', self::OWN_SLOT, '--exclusions', self::$work . '/ex-call.json');
		self::assertStringContainsString('excluded=1', $exOut, 'the closed list accepts every kind the builder makes');
	}

	public function testAnOwnInstanceThatIsNotClassEqualsExpressionIsRefused(): void
	{
		foreach ([ 'Fix\Core\Slot', '1bad=new X()', "Fix\Core\Slot=new (", 'Fix\Core\Slot=1; 2' ] as $bad) {
			[ $rc, $out ] = $this->wiring(dirname(__DIR__) . '/bin/mutate-engine', '--own-instance', $bad);
			self::assertSame(2, $rc, $bad . ': ' . substr($out, 0, 400));
			self::assertStringContainsString('--own-instance', $out);
		}
	}

	/** D-CALL, D-ASSIGN, D-OWN: each operator switched off (or the assignment removed without its uses) — the test notices. */
	public function testDiversionsOfTheThreeOperatorsAreNoticed(): void
	{
		$diversions = [
			'D-CALL'   => [ '/\$add\(\'call\'/', 'false && $add(\'call\'', 'stmtLoose', 'call' ],
			'D-ASSIGN' => [ '/if \(self::mentions\(\$next, \$var\)\) \{/', 'if (false) {', 'assignLoose', 'assign' ],
			'D-OWN'    => [ '/if \(\$this->own !== null && \$n instanceof/', 'if (false && $n instanceof', 'paramLoose', 'own' ],
		];
		foreach ($diversions as $id => [ $pattern, $replacement, $func, $kind ]) {
			[ , $out, $rows ] = $this->wiring($this->mutantEngine('MutationBuilder', $pattern, $replacement), '--own-instance', self::OWN_SLOT);
			self::assertTrue($this->verdict($rows, $func, 'body', '', 'CAUGHT'), "{$id}: the run did not happen: " . substr($out, 0, 400));
			self::assertFalse($this->verdict($rows, $func, $kind, '', 'SURVIVED'), "{$id} went unnoticed: " . substr($out, 0, 400));
		}
	}

	public function testDenselyCoveredFunctionIsAllCaught(): void
	{
		$this->fns('Fix\Core\Calc::tight');
		[ $rc, $out ] = $this->proCalled();
		self::assertSame(0, $rc, substr($out, 0, 1500));
	}

	public function testSelectDepsKeepsTheVerdict(): void
	{
		foreach ([ 'Other' => 'X', 'Other2' => 'Y' ] as $class => $test) {
			file_put_contents(self::$fx . '/tests/' . $class . 'Test.php', "<?php\nuse PHPUnit\\Framework\\TestCase;\nfinal class {$class}Test extends TestCase { public function test{$test}(): void { \$this->assertTrue(true); } }\n");
		}
		$this->fns('Fix\Core\Calc::sign', 'Fix\Core\Calc::tight');
		[ $rc, $out ] = $this->proCalled('--select', 'deps', '--out', self::$work . '/sel.tsv');
		$text = $this->text($this->tsv('sel.tsv'));
		self::assertSame(1, $rc, substr($out, 0, 800));
		self::assertStringContainsString('mutate-engine: select Calc → 1 test files', $out);
		self::assertMatchesRegularExpression('/Calc::sign\tbranch\t.*SURVIVED/', $text);
		self::assertMatchesRegularExpression('/Calc::tight\tbody\t.*CAUGHT/', $text);
	}

	public function testCannotWorkExitsTwo(): void
	{
		self::assertSame(2, $this->engineHere('--scope', 'pro-called')[0], 'pro-called without --functions');
		self::assertSame(2, $this->engineHere('--scope', 'bogus')[0], 'invalid scope');
		$nodep = self::$work . '/nodep';
		if (! is_dir($nodep)) {
			mkdir($nodep, 0700);
		}
		self::assertSame(2, $this->engine(dirname(__DIR__) . '/bin/mutate-engine', $nodep, '--scope', 'all')[0], 'vendor/php-parser missing (NO_DEP)');
		$this->fns('Fix\Core\Calc::nonexistent');
		self::assertSame(2, $this->proCalled()[0], 'function from the list was not found');
		file_put_contents(self::$fx . '/tests/bootstrap.php', "<?php\nthrow new Exception(\"x\");\n");
		$this->fns('Fix\Core\Calc::tight');
		self::assertSame(2, $this->proCalled()[0], 'red baseline — 2, not “all caught”');
	}

	public function testChangedScopePicksOnlyTheChangedFunction(): void
	{
		$git = function (string ...$args): void {
			$r = Process::run(array_values(array_merge([ 'git', '-C', self::$fx, '-c', 'user.email=t@t', '-c', 'user.name=t' ], $args)));
			self::assertSame(0, $r['code'], $r['output']);
		};
		$calc  = self::$fx . '/src/Core/Calc.php';
		$tests = self::$fx . '/tests/CalcTest.php';
		$git('init', '-q', '.');
		$git('add', '-A');
		$git('commit', '-q', '-m', 'base');
		file_put_contents($calc, str_replace('return $a + 1;', 'return $a + 2;', self::CALC));
		file_put_contents($tests, str_replace('assertSame(4, (new Calc())->tight(3))', 'assertSame(5, (new Calc())->tight(3))', self::CALC_TEST));
		$git('commit', '-q', '-am', 'change');
		try {
			[ $rc, $out ] = $this->engineHere('--paths', 'src/Core', '--scope', 'changed', '--base', 'HEAD~1', '--test-cmd', self::$testCmd, '--list');
			self::assertSame(0, $rc, substr($out, 0, 600));
			self::assertStringContainsString('Calc::tight', $out);
			self::assertStringNotContainsString('Calc::sign', $out);
			self::assertStringNotContainsString('Warning', $out);
		} finally {
			TempTree::remove(self::$fx . '/.git');
			file_put_contents($calc, self::CALC);
			file_put_contents($tests, self::CALC_TEST);
		}
	}

	public function testAChangeWithoutPhpIsNothingToCheckNotAFailure(): void
	{
		$git = function (string ...$args): void {
			$r = Process::run(array_values(array_merge([ 'git', '-C', self::$fx, '-c', 'user.email=t@t', '-c', 'user.name=t' ], $args)));
			self::assertSame(0, $r['code'], $r['output']);
		};
		$git('init', '-q', '.');
		$git('add', '-A');
		$git('commit', '-q', '-m', 'base');
		file_put_contents(self::$fx . '/notes.txt', "a change that is not PHP\n");
		$git('add', '-A');
		$git('commit', '-q', '-m', 'docs only');
		try {
			[ $rc, $out ] = $this->engineHere('--paths', 'src/Core', '--scope', 'changed', '--base', 'HEAD~1', '--test-cmd', self::$testCmd);
			self::assertSame(0, $rc, 'a pull request that changes no PHP has nothing to mutate and must not fail the step: ' . $out);
			self::assertStringContainsString('nothing to check', $out);
			[ $rc ] = $this->engineHere('--paths', 'src/Core', '--scope', 'changed', '--base', 'no-such-ref', '--test-cmd', self::$testCmd);
			self::assertSame(2, $rc, 'an unknown base is still a refusal, not "nothing to check"');
		} finally {
			TempTree::remove(self::$fx . '/.git');
			@unlink(self::$fx . '/notes.txt');
		}
	}

	public function testDiversionEmptyDiffIsAFailureIsNoticed(): void
	{
		$mutant = $this->mutantEngine('Scope', '/if \(\$diffRc !== 0\) \{/', 'if ($diffLines === []) {');
		$git    = function (string ...$args): void {
			$r = Process::run(array_values(array_merge([ 'git', '-C', self::$fx, '-c', 'user.email=t@t', '-c', 'user.name=t' ], $args)));
			self::assertSame(0, $r['code'], $r['output']);
		};
		$git('init', '-q', '.');
		$git('add', '-A');
		$git('commit', '-q', '-m', 'base');
		file_put_contents(self::$fx . '/notes.txt', "x\n");
		$git('add', '-A');
		$git('commit', '-q', '-m', 'docs only');
		try {
			[ $rc ] = $this->engine($mutant, self::$fx, '--paths', 'src/Core', '--scope', 'changed', '--base', 'HEAD~1', '--test-cmd', self::$testCmd);
			self::assertSame(2, $rc, 'with an empty diff taken for a failure the step is red — D-ENG12: testAChangeWithoutPhpIsNothingToCheckNotAFailure turns red on it');
		} finally {
			TempTree::remove(self::$fx . '/.git');
			@unlink(self::$fx . '/notes.txt');
		}
	}

	public function testFormsOfPhp(): void
	{
		file_put_contents(self::$fx . '/src/Core/Forms.php', self::FORMS);
		[ , $listing ] = $this->engineHere('--paths', 'src/Core', '--scope', 'all', '--test-cmd', self::$testCmd, '--list');
		$lines = explode("\n", $listing);
		$cnt   = static function (string $func, string $kind) use ($lines): int {
			return count(array_filter($lines, static fn (string $l): bool => str_contains($l, "Forms::{$func}\t{$kind}\t")));
		};
		$has   = static function (string $func, string $kind, string $needle) use ($lines): bool {
			foreach ($lines as $l) {
				if (str_contains($l, "Forms::{$func}\t{$kind}\t") && str_contains($l, $needle)) {
					return true;
				}
			}
			return false;
		};
		self::assertSame(3, $cnt('matchForm', 'branch'), 'match: one mutation per arm');
		self::assertSame(1, $cnt('staticClosure', 'branch'));
		self::assertSame(4, $cnt('nested', 'branch'));
		self::assertSame(3, $cnt('defaults', 'param'));
		self::assertTrue($has('defaults', 'param', '$a → 5') && $has('defaults', 'param', '$s → null') && $has('defaults', 'param', '$arr → []'));
		self::assertSame(4, $cnt('arrays', 'field'));
		self::assertTrue($cnt('matchForm', 'body') === 1 && $cnt('nullsafe', 'body') === 1 && $cnt('nested', 'body') === 1);
		self::assertSame(1, $cnt('nullsafe', 'branch'));
		self::assertSame(2, $cnt('other', 'branch'));
		self::assertSame(2, $cnt('shortCircuit', 'branch'));
		self::assertSame(1, $cnt('coalesceAssign', 'branch'));
		self::assertTrue($has('arrays', 'field', "field 'c' removed") && $has('arrays', 'field', 'list element removed'));
		self::assertSame(1, $cnt('braceless', 'branch'));
		$this->fns(...array_map(static fn (string $n): string => 'Fix\Core\Forms::' . $n, [ 'other', 'shortCircuit', 'coalesceAssign', 'nullsafe', 'braceless', 'matchForm', 'nested', 'defaults', 'arrays', 'staticClosure' ]));
		file_put_contents(self::$fx . '/tests/FormsTest.php', self::FORMS_TEST);
		[ $frc, $out ] = $this->proCalled('--out', self::$work . '/forms.tsv');
		$rows = $this->tsv('forms.tsv');
		self::assertLessThanOrEqual(1, $frc, substr($out, 0, 1500));
		foreach ($rows as $r) {
			self::assertNotContains('INVALID', $r, 'INVALID present: mutant with a syntax error');
		}
		self::assertTrue($this->verdict($rows, 'Forms::other', 'branch', 'case 1', 'CAUGHT') && $this->verdict($rows, 'Forms::other', 'branch', 'default', 'SURVIVED'));
		self::assertTrue($this->verdict($rows, 'Forms::shortCircuit', 'branch', 'right side only', 'SURVIVED') && $this->verdict($rows, 'Forms::shortCircuit', 'branch', 'left side only', 'CAUGHT'));
		self::assertTrue($this->verdict($rows, 'Forms::coalesceAssign', 'branch', '??=', 'CAUGHT'));
		self::assertTrue($this->verdict($rows, 'Forms::nullsafe', 'branch', '?->', 'CAUGHT'));
		self::assertTrue($this->verdict($rows, 'Forms::arrays', 'field', "field 'a'", 'CAUGHT') && $this->verdict($rows, 'Forms::arrays', 'field', "field 'c'", 'SURVIVED') && $this->verdict($rows, 'Forms::arrays', 'field', 'list element', 'SURVIVED'));
		$braceless = array_filter($rows, static fn (array $r): bool => count($r) > 5 && str_contains($r[1], 'braceless') && $r[2] === 'branch' && in_array($r[5], [ 'CAUGHT', 'SURVIVED' ], true));
		self::assertNotEmpty($braceless, 'braceless if: no verdict');
	}

	public function testInvalidMutantIsAViolationInBlockModeAndOnlyReportedInReportMode(): void
	{
		$this->fns('Fix\Core\Calc::tight');
		$env = [ 'PATH' => $this->failingLintPath() ];
		[ $rc, $out ] = $this->proCalledEnv($env, '--mode', 'block');
		self::assertSame(1, $rc, 'a mutant that does not build means the place was not checked: not green — ' . substr($out, 0, 1200));
		self::assertMatchesRegularExpression('/INVALID=[1-9]/', $out);
		self::assertStringContainsString('not checked', $out);
		self::assertSame(0, $this->proCalledEnv($env, '--mode', 'report')[0], 'report mode does not block');
	}

	public function testEmptyScopeAllIsRefusedNotGreen(): void
	{
		mkdir(self::$fx . '/src/Blank', 0700, true);
		file_put_contents(self::$fx . '/src/Blank/Nothing.php', "<?php\n\nnamespace Fix\\Blank;\n\nfinal class Nothing\n{\n}\n");
		[ $rc, $out ] = $this->engineHere('--paths', 'src/Blank', '--scope', 'all', '--test-cmd', self::$testCmd);
		self::assertSame(2, $rc, '“nothing to check” on a full scan means wrong paths, not success — ' . substr($out, 0, 600));
		self::assertStringContainsString('scope all gave no engine function', $out);
	}

	public function testMutationSkipNeedsAReasonAndTheReasonIsShown(): void
	{
		$write = static function (string $doc): void {
			file_put_contents(self::$fx . '/src/Core/Skip.php', "<?php\n\nnamespace Fix\\Core;\n\nfinal class Skip\n{\n\t{$doc}\n\tpublic function one(int \$a): int\n\t{\n\t\treturn \$a + 1;\n\t}\n}\n");
		};
		$this->fns('Fix\Core\Skip::one', 'Fix\Core\Calc::tight');
		$write('/** @mutation-skip */');
		[ $rc, $out ] = $this->proCalled();
		self::assertSame(2, $rc, substr($out, 0, 600));
		self::assertStringContainsString('@mutation-skip without a reason', $out);

		$write('/** @mutation-skip equivalent: the sum is symmetric */');
		$summary = self::$work . '/step-summary.md';
		@unlink($summary);
		[ $rc, $out ] = $this->proCalledEnv([ 'GITHUB_STEP_SUMMARY' => $summary ]);
		self::assertLessThanOrEqual(1, $rc, substr($out, 0, 600));
		$text = (string) @file_get_contents($summary);
		self::assertStringContainsString('Functions under @mutation-skip', $text);
		self::assertStringContainsString('equivalent: the sum is symmetric', $text);
	}

	public function testDiversionInvalidNotAViolationIsNoticed(): void
	{
		$mutant = $this->mutantEngine('Command', '/\(\$survived > 0 \|\| \$invalid > 0\) \? self::EXIT_SURVIVED/', '\$survived > 0 ? self::EXIT_SURVIVED');
		$this->fns('Fix\Core\Calc::tight');
		[ $rc ] = $this->engine($mutant, self::$fx, '--paths', 'src/Core', '--test-cmd', self::$testCmd, '--timeout', '60', '--scope', 'pro-called', '--functions', self::$work . '/fns.txt');
		self::assertSame(0, $rc, 'without “INVALID = violation” the run of the invalid mutants is green — D-ENG1: the check of code 1 turns red on this diversion');
	}

	public function testDiversionEmptyScopeAllGreenIsNoticed(): void
	{
		$mutant = $this->mutantEngine('Command', "/\\\$plan === \\[\\] && \\\$o->scope === 'all'/", 'false');
		mkdir(self::$fx . '/src/Blank', 0700, true);
		file_put_contents(self::$fx . '/src/Blank/Nothing.php', "<?php\n\nnamespace Fix\\Blank;\n\nfinal class Nothing\n{\n}\n");
		$r = Process::run([ 'php', $mutant, self::$fx, '--paths', 'src/Blank', '--scope', 'all', '--test-cmd', self::$testCmd ]);
		self::assertSame(0, $r['code'], 'without the refusal an empty full scan is green — D-ENG2: the check of code 2 turns red on this diversion');
	}

	public function testDiversionMutationSkipWithoutReasonAcceptedIsNoticed(): void
	{
		$mutant = $this->mutantEngine('MutationBuilder', "/if \\(!preg_match\\('\\/@mutation-skip/", "if (false && !preg_match('/@mutation-skip");
		file_put_contents(self::$fx . '/src/Core/Skip.php', "<?php\n\nnamespace Fix\\Core;\n\nfinal class Skip\n{\n\t/** @mutation-skip */\n\tpublic function one(int \$a): int\n\t{\n\t\treturn \$a + 1;\n\t}\n}\n");
		$this->fns('Fix\Core\Skip::one', 'Fix\Core\Calc::tight');
		$r = Process::run([ 'php', $mutant, self::$fx, '--paths', 'src/Core', '--test-cmd', self::$testCmd, '--timeout', '60', '--scope', 'pro-called', '--functions', self::$work . '/fns.txt' ]);
		self::assertNotSame(2, $r['code'], 'without the reason check a bare tag is accepted — D-ENG3: the check of code 2 turns red on this diversion');
	}

	public function testSkipTestsKnownRed(): void
	{
		file_put_contents(self::$fx . '/tests/KnownRedTest.php', self::KNOWN_RED);
		$this->fns('Fix\Core\Calc::tight');
		self::assertSame(2, $this->proCalled()[0], 'without the flag, known red test → red baseline');
		self::assertSame(0, $this->proCalled('--skip-tests', 'KnownRedTest::testKnownRed')[0], 'with the flag, baseline is green');
	}

	public function testDiversionSurvivedIsNotAViolationIsNoticed(): void
	{
		$text    = (string) file_get_contents(dirname(__DIR__) . '/src/MutateEngine/Command.php');
		$mutated = preg_replace('/^(\t\t\$code\s+= )\(\$survived > 0 \|\| \$invalid > 0\) \? self::EXIT_SURVIVED : self::EXIT_OK; \/\/ MUT-EXIT.*$/m', '$1self::EXIT_OK;', $text, -1, $count);
		self::assertSame(1, $count, 'TEST BROKEN: D-MUT10 diversion was not applied');
		// The mutant Command is loaded before the real one: the engine's other classes come from the package autoloader.
		$mutantFile = self::$work . '/MutantCommand.php';
		file_put_contents($mutantFile, (string) $mutated);
		$mutant = self::$work . '/mutant-engine.php';
		file_put_contents($mutant, "<?php\nrequire " . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ";\nrequire " . var_export($mutantFile, true) . ";\nexit((new \\Plathix\\DevBin\\MutateEngine\\Command())->run(array_slice(\$argv, 1), STDOUT, STDERR));\n");
		$this->fns('Fix\Core\Calc::sign');
		[ $rc ] = $this->engine($mutant, self::$fx, '--paths', 'src/Core', '--test-cmd', self::$testCmd, '--timeout', '60', '--scope', 'pro-called', '--functions', self::$work . '/fns.txt');
		self::assertSame(0, $rc, 'without “SURVIVED = violation”, code 0 — check 1 turns red on this diversion');
	}

	private const ALT = <<<'PHP'
<?php
namespace Fix\Alt;

class Thing
{
	public function ten(): int
	{
		return 10;
	}
}

PHP;

	/**
	 * Makes the fixture product declare its PHP the way a real one does: PSR-4 roots in composer.json, a main plugin file, and a
	 * package profile that says which directories never ship. The engine takes its scope from these, nowhere else.
	 *
	 * @param array<string,string> $psr4
	 * @param list<string>         $devOnly
	 */
	private function product(array $psr4, array $devOnly = []): void
	{
		if (! is_dir(self::$fx . '/bin')) {
			mkdir(self::$fx . '/bin', 0700, true);
		}
		file_put_contents(self::$fx . '/fixture.php', "<?php\n/**\n * Plugin Name: Fixture\n */\n");
		file_put_contents(self::$fx . '/composer.json', (string) json_encode([ 'autoload' => [ 'psr-4' => $psr4 ] ]));
		file_put_contents(self::$fx . '/bin/zip-profile.json', (string) json_encode([ 'dev_only_dirs' => $devOnly ]));
		foreach ([ 'src/Alt', 'src/Dev' ] as $dir) {
			if (! is_dir(self::$fx . '/' . $dir)) {
				mkdir(self::$fx . '/' . $dir, 0700, true);
			}
		}
		file_put_contents(self::$fx . '/src/Alt/Thing.php', self::ALT);
		file_put_contents(self::$fx . '/src/Dev/Forms.php', str_replace('namespace Fix\Core;', 'namespace Fix\Dev;', self::FORMS));
	}

	public function testTheScopeIsTheProductsOwnAutoloadedPhp(): void
	{
		$this->product([ 'Fix\\Alt\\' => 'src/Alt/' ]);
		[ $rc, $out ] = $this->engineHere('--scope', 'all', '--list', '--test-cmd', self::$testCmd);
		self::assertSame(0, $rc, $out);
		self::assertStringContainsString("src/Alt/Thing.php\tFix\\Alt\\Thing::ten", $out, 'a directory the product autoloads is mutated');
		self::assertStringNotContainsString('src/Core/', $out, 'a directory it does not autoload is not');
		[ $rc, $changed ] = $this->engineHere('--scope', 'changed', '--base', 'HEAD', '--list', '--test-cmd', self::$testCmd);
		self::assertStringNotContainsString('no autoload', $changed, 'every mode reads the same declaration');
	}

	public function testWhatThePackageProfileSaysNeverShipsIsNotMutated(): void
	{
		$this->product([ 'Fix\\' => 'src/' ], [ 'src/Dev' ]);
		[ $rc, $out ] = $this->engineHere('--scope', 'all', '--list', '--test-cmd', self::$testCmd);
		self::assertSame(0, $rc, $out);
		self::assertStringContainsString('src/Core/Calc.php', $out);
		self::assertStringContainsString('src/Alt/Thing.php', $out);
		self::assertStringNotContainsString('src/Dev/Forms.php', $out, 'a dev-only directory is not part of the product');
		self::assertSame(1, substr_count($out, "src/Alt/Thing.php\tFix\\Alt\\Thing::ten\tbody\t"), 'nested PSR-4 roots do not count a file twice');
	}

	public function testNestedAutoloadRootsCountAFileOnce(): void
	{
		$this->product([ 'Fix\\' => 'src/', 'Fix\\Alt\\' => 'src/Alt/' ], [ 'src/Dev' ]);
		[ , $out ] = $this->engineHere('--scope', 'all', '--list', '--test-cmd', self::$testCmd);
		self::assertSame(1, substr_count($out, "src/Alt/Thing.php\tFix\\Alt\\Thing::ten\tbody\t"));
	}

	public function testExplicitPathsOverrideTheDeclaration(): void
	{
		$this->product([ 'Fix\\Alt\\' => 'src/Alt/' ]);
		[ $rc, $out ] = $this->engineHere('--scope', 'all', '--paths', 'src/Core/Calc.php', '--list', '--test-cmd', self::$testCmd);
		self::assertSame(0, $rc, $out);
		self::assertStringContainsString('src/Core/Calc.php', $out);
		self::assertStringNotContainsString('src/Alt/', $out);
	}

	public function testWithoutPathsAndWithoutADeclarationTheEngineRefusesInsteadOfGuessing(): void
	{
		[ $rc, $out ] = $this->engineHere('--scope', 'all', '--list', '--test-cmd', self::$testCmd);
		self::assertSame(2, $rc, $out);
		self::assertStringContainsString('no --paths', $out);

		$this->product([]);
		[ $rc, $out ] = $this->engineHere('--scope', 'all', '--list', '--test-cmd', self::$testCmd);
		self::assertSame(2, $rc, 'a product that autoloads no directory has no scope: ' . $out);
		self::assertStringContainsString('autoload.psr-4', $out);
	}

	public function testTheTestCommandRunsUnderTheMemoryCap(): void
	{
		$script = self::$work . '/cap.php';
		file_put_contents($script, "<?php\nfile_put_contents(" . var_export(self::$work . '/cap.txt', true) . ", trim((string) shell_exec('ulimit -v')));\nexit(0);\n");
		@unlink(self::$work . '/cap.txt');
		$this->fns('Fix\Core\Calc::tight');
		$this->engineHere('--paths', 'src/Core', '--scope', 'pro-called', '--functions', self::$work . '/fns.txt', '--test-cmd', 'php ' . $script, '--memory-kb', '3145728', '--max-mutants', '1', '--mode', 'report', '--timeout', '60');
		self::assertSame('3145728', is_file(self::$work . '/cap.txt') ? (string) file_get_contents(self::$work . '/cap.txt') : 'the test command did not run');
		[ $rc ] = $this->engineHere('--paths', 'src/Core', '--scope', 'all', '--memory-kb', 'lots', '--list', '--test-cmd', self::$testCmd);
		self::assertSame(2, $rc, 'a memory cap that is not a number is refused');
	}

	public function testDiversionDeclarationIgnoredIsNoticed(): void
	{
		$this->product([ 'Fix\\Alt\\' => 'src/Alt/' ]);
		$mutant = $this->mutantEngine('Options', '/self::fromProduct\(\$root\)/', "[ 'src/Core', [] ]");
		[ , $out ] = $this->engine($mutant, self::$fx, '--scope', 'all', '--list', '--test-cmd', self::$testCmd);
		self::assertStringNotContainsString('src/Alt/Thing.php', $out, 'the diversion ignores the declaration — D-ENG8: testTheScopeIsTheProductsOwnAutoloadedPhp turns red on it');
	}

	public function testDiversionDevOnlyIgnoredIsNoticed(): void
	{
		$this->product([ 'Fix\\' => 'src/' ], [ 'src/Dev' ]);
		$mutant = $this->mutantEngine('Planner', '/\$this->o->exclude\)/', '[])');
		[ , $out ] = $this->engine($mutant, self::$fx, '--scope', 'all', '--list', '--test-cmd', self::$testCmd);
		self::assertStringContainsString('src/Dev/Forms.php', $out, 'the diversion drops the dev-only list — D-ENG9: testWhatThePackageProfileSaysNeverShipsIsNotMutated turns red on it');
	}

	public function testDiversionMemoryCapRemovedIsNoticed(): void
	{
		$script = self::$work . '/cap2.php';
		file_put_contents($script, "<?php\nfile_put_contents(" . var_export(self::$work . '/cap2.txt', true) . ", trim((string) shell_exec('ulimit -v')));\nexit(0);\n");
		@unlink(self::$work . '/cap2.txt');
		$mutant = $this->mutantEngine('TestRunner', "/' && ulimit -v ' \\. \\\$this->memoryKb \\. ' && TMPDIR=' \\./", "' && TMPDIR=' .");
		$this->fns('Fix\Core\Calc::tight');
		$this->engine($mutant, self::$fx, '--paths', 'src/Core', '--scope', 'pro-called', '--functions', self::$work . '/fns.txt', '--test-cmd', 'php ' . $script, '--memory-kb', '3145728', '--max-mutants', '1', '--mode', 'report', '--timeout', '60');
		self::assertNotSame('3145728', is_file(self::$work . '/cap2.txt') ? (string) file_get_contents(self::$work . '/cap2.txt') : '', 'the diversion removes the cap — D-ENG10: testTheTestCommandRunsUnderTheMemoryCap turns red on it');
	}

	public function testARealFreeFunctionBodyMutationIsCaughtAndTheSourceIsUntouched(): void
	{
		$path = self::$free . '/src/Core/FolderRepository.php';
		if (! is_file($path) || ! is_file(self::$free . '/phpunit.xml.dist') || getenv('PLX_MUTATE_FIXTURE_ONLY') !== false) {
			self::markTestSkipped('no real Free function or PLX_MUTATE_FIXTURE_ONLY is enabled');
		}
		file_put_contents(self::$work . '/real.txt', "Plathix\\Core\\FolderRepository::getById\n");
		$before = (string) file_get_contents($path);
		[ $rc, $out ] = $this->engine(dirname(__DIR__) . '/bin/mutate-engine', self::$free, '--scope', 'pro-called', '--functions', self::$work . '/real.txt', '--out', self::$work . '/real.tsv');
		if ($rc === 2) {
			// Code 2 means “the engine cannot run” (shared live Free directory: copy failed or baseline is red), not a mutation verdict.
			self::markTestSkipped('the live Free directory is currently unsuitable for a run: ' . substr(trim($out), -300));
		}
		self::assertLessThanOrEqual(1, $rc);
		self::assertMatchesRegularExpression('/FolderRepository::getById\tbody\t.*CAUGHT/', $this->text($this->tsv('real.tsv')));
		self::assertSame($before, (string) file_get_contents($path), 'the original Free file was changed by the run (hard links were not broken)');
	}
}

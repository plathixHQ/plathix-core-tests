<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\TreeSweep\Command;

/**
 * Check the tree by pattern classes. Patterns are caller-provided data; here they are neutral samples. Each test keeps a pair:
 * a violating example turns red, a clean one turns green; a search failure or empty data means “cannot judge,” not “clean.”
 */
final class TreeSweepCommandTest extends TestCase
{
	private string $base;
	private string $tree;

	protected function setUp(): void
	{
		$this->base = sys_get_temp_dir() . '/plx-sweep-' . bin2hex(random_bytes(4));
		$this->tree = $this->base . '/stage';
		$this->put('src/A.php', "<?php\n// clean line\n");
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->base);
	}

	private function put(string $rel, string $text): void
	{
		$path = $this->tree . '/' . $rel;
		if (! is_dir(dirname($path))) {
			mkdir(dirname($path), 0700, true);
		}
		file_put_contents($path, $text);
	}

	/**
	 * @param array<mixed> $rules
	 * @return array{0:int,1:string,2:string}
	 */
	private function sweep(array $rules, ?string $allow = null, ?string $tree = null): array
	{
		$file = $this->base . '/rules.json';
		file_put_contents($file, (string) json_encode($rules));
		$args = [ $tree ?? $this->tree, $file ];
		if ($allow !== null) {
			file_put_contents($this->base . '/allow', $allow);
			$args[] = '--allowlist=' . $this->base . '/allow';
		}
		return CommandRunner::run(new Command(), $args);
	}

	/**
	 * @param  array<string,mixed> $extra
	 * @return array<string,mixed>
	 */
	private static function one(string $pattern, array $extra = []): array
	{
		return [ 'classes' => [ array_merge([ 'message' => 'marker found', 'pattern' => $pattern ], $extra) ] ];
	}

	public function testACleanTreePassesAndAMatchIsBlockedWithTheLineAndTheTotal(): void
	{
		self::assertSame(0, $this->sweep(self::one('SECRET-[0-9]+'))[0]);
		$this->put('src/B.php', "<?php\n// see SECRET-42 here\n");
		[ $rc, , $err ] = $this->sweep(self::one('SECRET-[0-9]+'));
		self::assertSame(1, $rc);
		self::assertStringContainsString("BLOCKED: marker found:\n", $err);
		self::assertStringContainsString('stage/src/B.php:2:// see SECRET-42 here', $err);
		self::assertStringContainsString('(1 line(s) total)', $err);
	}

	public function testEveryClassRunsAndEachFailureIsNamed(): void
	{
		$this->put('a.txt', "SECRET-1\n");
		$this->put('b.txt', "Тайна\n");
		[ $rc, , $err ] = $this->sweep([ 'classes' => [
			[ 'message' => 'first class', 'pattern' => 'SECRET-[0-9]' ],
			[ 'message' => 'second class', 'pattern' => '\p{Cyrillic}', 'pcre2' => true ],
		] ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('BLOCKED: first class:', $err);
		self::assertStringContainsString('BLOCKED: second class:', $err);
		self::assertStringContainsString('b.txt:1:Тайна', $err);
	}

	public function testTheOptOutDropsExactlyTheAllowedPathAndText(): void
	{
		$this->put('x/keep.sh', "PATTERN = SECRET-1\n");
		$this->put('x/other.sh', "PATTERN = SECRET-1\n");
		[ $rc, , $err ] = $this->sweep(self::one('SECRET-[0-9]'), "x/keep.sh\tPATTERN = SECRET-1\n");
		self::assertSame(1, $rc, 'the same text in another file is not allowed');
		self::assertStringContainsString('x/other.sh:1:', $err);
		self::assertStringNotContainsString('x/keep.sh', $err);

		unlink($this->tree . '/x/other.sh');
		self::assertSame(0, $this->sweep(self::one('SECRET-[0-9]'), "x/keep.sh\tPATTERN = SECRET-1\n")[0], 'every hit allowed — clean, not "did not run"');
		self::assertSame(1, $this->sweep(self::one('SECRET-[0-9]', [ 'opt_out' => false ]), "x/keep.sh\tPATTERN = SECRET-1\n")[0], 'a class without opt-out ignores the allowlist');
	}

	public function testGlobSetsAndTheRootPlaceholderNarrowTheSearch(): void
	{
		$this->put('tests/T.php', "SECRET-1\n");
		$this->put('vendor/lib.php', "SECRET-2\n");
		$rules = [
			'globs'   => [ 'base' => [ '!**/vendor/**' ], 'wording' => [ '@base', '!**/{root}/tests/**' ] ],
			'classes' => [ [ 'message' => 'marker found', 'pattern' => 'SECRET-[0-9]', 'globs' => [ '@wording' ] ] ],
		];
		self::assertSame(0, $this->sweep($rules)[0]);
		$this->put('src/C.php', "SECRET-3\n");
		[ $rc, , $err ] = $this->sweep($rules);
		self::assertSame(1, $rc);
		self::assertStringContainsString('src/C.php', $err);
		self::assertStringNotContainsString('tests/T.php', $err);
		self::assertStringNotContainsString('vendor/lib.php', $err);
	}

	public function testTheLimitShortensTheListButNotTheTotal(): void
	{
		$this->put('m.txt', "SECRET-1\nSECRET-2\nSECRET-3\n");
		[ $rc, , $err ] = $this->sweep(self::one('SECRET-[0-9]', [ 'limit' => 2 ]));
		self::assertSame(1, $rc);
		self::assertStringContainsString('m.txt:2:SECRET-2', $err);
		self::assertStringNotContainsString('m.txt:3:', $err);
		self::assertStringContainsString('(3 line(s) total)', $err);
	}

	public function testCaseAndHiddenAndIgnoredFilesFollowTheFlags(): void
	{
		$this->put('.hidden.txt', "SECRET-1\n");
		// `.ignore`, not `.gitignore`: the tree is not a git repository, and `rg` reads `.gitignore` only inside a repository.
		$this->put('.ignore', "ignored.txt\n");
		$this->put('ignored.txt', "SECRET-2\n");
		$this->put('upper.txt', "secret-3\n");
		self::assertSame(0, $this->sweep(self::one('SECRET-[0-9]'))[0], 'hidden, ignored and other-case lines are outside the default search');
		self::assertStringContainsString('upper.txt', $this->sweep(self::one('SECRET-[0-9]', [ 'ignore_case' => true ]))[2]);
		self::assertStringContainsString('.hidden.txt', $this->sweep(self::one('SECRET-[0-9]', [ 'hidden' => true ]))[2]);
		self::assertStringContainsString('ignored.txt', $this->sweep(self::one('SECRET-[0-9]', [ 'no_ignore' => true ]))[2]);
	}

	public function testWhatCannotBeJudgedIsNeverClean(): void
	{
		mkdir($this->base . '/empty', 0700, true);
		self::assertSame(2, $this->sweep(self::one('SECRET'), null, $this->base . '/empty')[0], 'a tree without files');
		self::assertSame(2, $this->sweep([ 'classes' => [] ])[0], 'no classes');
		self::assertSame(2, $this->sweep([ 'classes' => [ [ 'message' => 'm' ] ] ])[0], 'a class without a pattern');
		self::assertSame(2, $this->sweep(self::one('(unclosed'))[0], 'a search that fails');
		self::assertSame(2, $this->sweep(self::one('SECRET', [ 'globs' => [ '@nowhere' ] ]))[0], 'an undeclared glob set');
		self::assertSame(2, $this->sweep([ 'globs' => [ 'loop' => [ '@loop' ] ], 'classes' => [ [ 'message' => 'm', 'pattern' => 'x', 'globs' => [ '@loop' ] ] ] ])[0], 'a set that refers to itself');
		self::assertSame(2, CommandRunner::run(new Command(), [ $this->tree, $this->base . '/missing.json' ])[0], 'unreadable rules');
		file_put_contents($this->base . '/rules.json', (string) json_encode(self::one('SECRET')));
		self::assertSame(2, CommandRunner::run(new Command(), [ $this->tree, $this->base . '/rules.json', '--allowlist=' . $this->base . '/missing' ])[0], 'unreadable allowlist');
		self::assertSame(2, CommandRunner::run(new Command(), [ $this->tree ])[0], 'usage');
	}

	public function testTheResultDoesNotDependOnTheCallersDirectory(): void
	{
		$this->put('tests/T.php', "SECRET-1\n");
		$rules = [ 'classes' => [ [ 'message' => 'marker found', 'pattern' => 'SECRET-[0-9]', 'globs' => [ '!**/{root}/tests/**' ] ] ] ];
		mkdir($this->base . '/sibling');
		$cwd = (string) getcwd();
		chdir($this->base . '/sibling');
		try {
			[ $rc, , $err ] = $this->sweep($rules);
		} finally {
			chdir($cwd);
		}
		self::assertSame(0, $rc, 'from a sibling directory the exclusion still holds: ' . $err);
	}

	public function testRulesAreTakenFromAPartOfAProfileByJsonPointer(): void
	{
		$profile = $this->base . '/profile.json';
		file_put_contents($profile, (string) json_encode([
			'allow'        => [ 'src' ],
			'content/sweep' => self::one('SECRET-[0-9]+'),
		]));
		$at = fn (string $pointer): array => CommandRunner::run(new Command(), [ $this->tree, $profile . $pointer ]);
		self::assertSame(0, $at('#/content~1sweep')[0], 'a clean tree under the rules found at the pointer');
		$this->put('src/B.php', "SECRET-7\n");
		[ $rc, , $err ] = $at('#/content~1sweep');
		self::assertSame(1, $rc);
		self::assertStringContainsString('stage/src/B.php:1:SECRET-7', $err);
		[ $rc, , $err ] = $at('#/absent');
		self::assertSame(2, $rc, 'a part that is not there cannot be judged');
		self::assertStringContainsString('profile.json#/absent', $err);
		self::assertSame(2, $at('#/allow')[0], 'a part without classes cannot be judged');
		self::assertSame(2, $at('#/content~1sweep/absent')[0], 'a missing deeper part is not its parent');
		self::assertSame(2, CommandRunner::run(new Command(), [ $this->tree, $profile ])[0], 'the whole profile is not a rule set');
	}
}

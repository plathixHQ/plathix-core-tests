<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\SnapshotComposition\Command;

/** Public mirror snapshot composition: only items declared by the publication profile, only regular files. */
final class SnapshotCompositionCommandTest extends TestCase
{
	private string $base;
	private string $stage;
	private string $profile;

	protected function setUp(): void
	{
		$this->base    = sys_get_temp_dir() . '/plx-snapcomp-' . bin2hex(random_bytes(4));
		$this->stage   = $this->base . '/stage';
		$this->profile = $this->base . '/profile.json';
		file_put_contents($this->mk('main.php'), "<?php\n");
		file_put_contents($this->mk('src/A.php'), "<?php\n");
		file_put_contents($this->mk('docs/user/guide.md'), "guide\n");
		file_put_contents($this->mk('bin/data.json'), "{}\n");
		file_put_contents($this->mk('README.md'), "readme\n");
		file_put_contents($this->profile, (string) json_encode([
			'snapshot_paths' => [ 'main.php', 'src', 'docs/user', 'tests' ],
			'exclude_paths'  => [ 'tests/stand' ],
			'purge'          => [ 'src/Dev' ],
			'generated'      => [ 'README.md' => 'PUBLIC-README.md' ],
		]));
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->base);
	}

	private function mk(string $rel): string
	{
		$path = $this->stage . '/' . $rel;
		if (! is_dir(dirname($path))) {
			mkdir(dirname($path), 0700, true);
		}
		return $path;
	}

	/** @return array{0:int,1:string,2:string} */
	private function check(?string $stage = null): array
	{
		return CommandRunner::run(new Command(), [ $stage ?? $this->stage, $this->profile ]);
	}

	public function testTheDeclaredCompositionHolds(): void
	{
		[ $rc, $out, $err ] = $this->check();
		self::assertSame(0, $rc, $err);
		self::assertStringContainsString('(5 files)', $out);
	}

	public function testEveryKindOfViolationIsListed(): void
	{
		file_put_contents($this->mk('stray.txt'), "x\n");
		file_put_contents($this->mk('docs/internal.md'), "x\n");
		file_put_contents($this->mk('docs/username.md'), "x\n");
		file_put_contents($this->mk('tests/stand/S.php'), "x\n");
		file_put_contents($this->mk('src/Dev/Rule.php'), "x\n");
		symlink($this->stage . '/main.php', $this->mk('src/link.php'));
		[ $rc, , $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString('not in the declared composition: stray.txt', $err);
		self::assertStringContainsString('not in the declared composition: docs/internal.md', $err, 'only docs/user is declared');
		self::assertStringContainsString('not in the declared composition: docs/username.md', $err, 'a path prefix is not a directory');
		self::assertStringContainsString('under an excluded path: tests/stand/S.php', $err);
		self::assertStringContainsString('under an excluded path: src/Dev/Rule.php', $err);
		self::assertStringContainsString('not a regular file (symlink or special file): src/link.php', $err);
	}

	public function testWhatCannotBeJudgedIsNeverHolds(): void
	{
		mkdir($this->base . '/empty');
		self::assertSame(2, $this->check($this->base . '/empty')[0]);
		self::assertSame(2, $this->check($this->base . '/absent')[0]);
		file_put_contents($this->profile, '{"snapshot_paths":[]}');
		self::assertSame(2, $this->check()[0]);
		self::assertSame(2, CommandRunner::run(new Command(), [ $this->stage ])[0]);
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\NoShell\Command;
use Plathix\DevBin\Support\Process;

/** check-no-shell: a real git repository; tracked files, a shebang without an extension, spec/, symlinks, not a repository. */
final class NoShellCommandTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-noshell-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/src', 0700, true);
		file_put_contents($this->dir . '/src/a.php', "<?php\n");
		file_put_contents($this->dir . '/tool.js', "#!/usr/bin/env node\n");
		file_put_contents($this->dir . '/notes.md', "# bash comment\n");
		Process::run([ 'git', '-C', $this->dir, 'init', '-q' ]);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	private function track(string $path, string $text): void
	{
		@mkdir(dirname($this->dir . '/' . $path), 0700, true);
		file_put_contents($this->dir . '/' . $path, $text);
		chmod($this->dir . '/' . $path, 0755);
	}

	/**
	 * @param list<string> $args
	 * @return array{0:int,1:string,2:string}
	 */
	private function check(array $args = []): array
	{
		Process::run([ 'git', '-C', $this->dir, 'add', '-A' ]);
		return CommandRunner::run(new Command(), array_merge($args, [ $this->dir ]));
	}

	public function testACleanTreeIsGreen(): void
	{
		[ $rc, $out ] = $this->check();
		self::assertSame(0, $rc);
		self::assertStringContainsString('OK', $out);
	}

	public function testAShellByExtensionIsRed(): void
	{
		$this->track('bin/run.sh', "echo 1\n");
		[ $rc, , $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString('shell: bin/run.sh', $err);
	}

	/** @return array<string,array{0:string}> */
	public static function shebangs(): array
	{
		return [
			'env bash' => [ "#!/usr/bin/env bash\n" ],
			'sh' => [ "#!/bin/sh\n" ],
			'dash' => [ "#!/bin/dash\n" ],
			'ksh' => [ "#!/bin/ksh\n" ],
			'ash' => [ "#!/bin/ash\n" ],
			'csh' => [ "#!/bin/csh\n" ],
			'tcsh' => [ "#!/usr/bin/tcsh\n" ],
			'fish' => [ "#!/usr/bin/env fish\n" ],
			'busybox' => [ "#!/bin/busybox sh\n" ],
			'env -S zsh' => [ "#!/usr/bin/env -S zsh -f\n" ],
		];
	}

	/** @dataProvider shebangs */
	public function testAShebangWithoutExtensionIsRed(string $line): void
	{
		$this->track('hooks/pre-commit', $line . "echo hi\n");
		[ $rc, , $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString('shell: hooks/pre-commit', $err);
	}

	public function testNonShellShebangsAndTextMentionsAreGreen(): void
	{
		$this->track('bin/tool', "#!/usr/bin/env php\n<?php\n");
		$this->track('bin/py', "#!/usr/bin/env python3\n");
		$this->track('docs/readme.txt', "sh\n");
		[ $rc ] = $this->check();
		self::assertSame(0, $rc);
	}

	public function testUntrackedAndSymlinkAreIgnored(): void
	{
		file_put_contents($this->dir . '/untracked.sh', "#!/bin/sh\n");
		symlink($this->dir . '/src/a.php', $this->dir . '/link.sh');
		Process::run([ 'git', '-C', $this->dir, 'add', '--', 'src', 'tool.js', 'notes.md', 'link.sh' ]);
		[ $rc ] = CommandRunner::run(new Command(), [ $this->dir ]);
		self::assertSame(0, $rc);
	}

	public function testSpecIsSkippedByDefaultAndCheckedWithTheFlag(): void
	{
		$this->track('spec/pkg/class-find.sh', "#!/bin/bash\n");
		[ $rc, , $err ] = $this->check();
		self::assertSame(0, $rc);
		self::assertStringContainsString('1 shell file', $err);
		[ $rc2, , $err2 ] = $this->check([ '--include-spec' ]);
		self::assertSame(1, $rc2);
		self::assertStringContainsString('shell: spec/pkg/class-find.sh', $err2);
	}

	public function testNotARepositoryIsARefusalNotAGreen(): void
	{
		$plain = sys_get_temp_dir() . '/plx-noshell-plain-' . bin2hex(random_bytes(4));
		mkdir($plain, 0700, true);
		try {
			[ $rc, , $err ] = CommandRunner::run(new Command(), [ $plain ]);
			self::assertSame(2, $rc);
			self::assertStringContainsString('is not a git repository', $err);
		} finally {
			TempTree::remove($plain);
		}
	}

	public function testUnknownArgumentIsARefusal(): void
	{
		[ $rc ] = CommandRunner::run(new Command(), [ '--bogus' ]);
		self::assertSame(2, $rc);
	}
}

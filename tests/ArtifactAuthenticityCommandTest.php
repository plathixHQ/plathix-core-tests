<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\ArtifactAuthenticity\Command;
use Plathix\DevBin\Support\Process;

/**
 * Artifact authenticity: every file is compared with `git HEAD` after comments are stripped; only the version stamped
 * during the build is allowed to differ; generated files are allowed by list; `src` is checked through php-scoper (a
 * shim here). The repository and artifact are real, and the comment stripper is real (core-bin).
 */
final class ArtifactAuthenticityCommandTest extends TestCase
{
	private PluginTree $tree;

	private string $dir;

	private string $artifact;

	protected function setUp(): void
	{
		$this->tree     = new PluginTree('plathix');
		$this->dir      = sys_get_temp_dir() . '/plx-auth-' . bin2hex(random_bytes(4));
		$this->artifact = $this->dir . '/artifact';
		mkdir($this->artifact, 0700, true);
		$this->zip([]);
		$this->tree->put('plathix.php', "<?php\n/**\n * Plugin Name: T\n * Version:           1.0.0\n */\n// internal note\nrequire __DIR__ . '/includes/bootstrap.php';\n");
		$this->tree->put('includes/bootstrap.php', "<?php\ndefine('PLATHIX_VERSION', '1.0.0'); // note\n");
		$this->tree->put('readme.txt', "=== T ===\nStable tag: 1.0.0\n");
		$this->tree->put('src/A.php', "<?php\nnamespace Plathix;\n// comment to strip\nfinal class A {}\n");
		$this->tree->put('composer.lock', (string) json_encode([ 'packages' => [ [ 'name' => 'acme/lib' ] ] ]));
		Process::run([ 'git', '-C', $this->tree->root, 'init', '-q' ]);
		Process::run([ 'git', '-C', $this->tree->root, 'add', 'plathix.php', 'includes', 'readme.txt', 'src', 'uninstall.php', 'composer.lock' ]);
		Process::run([ 'git', '-C', $this->tree->root, '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'init' ]);
	}

	protected function tearDown(): void
	{
		$this->tree->remove();
		TempTree::remove($this->dir);
	}

	/** @param array<string,mixed> $override */
	private function zip(array $override): void
	{
		$this->tree->put('bin/zip-profile.json', (string) json_encode($override + [ 'generated_paths' => [ 'assets', 'BUILD_INFO' ] ]));
	}

	/** Artifact as produced by the build: HEAD files, stripped of comments, with the version stamped in. */
	private function build(string $version = '2.3.4'): void
	{
		TempTree::remove($this->artifact);
		mkdir($this->artifact, 0700, true);
		Process::run([ 'sh', '-c', 'git -C "$1" archive HEAD | tar -x -C "$2"', 'sh', $this->tree->root, $this->artifact ]);
		CoreBin::run('strip-comments', [ $this->artifact ]);
		$this->edit('plathix.php', fn (string $t): string => (string) preg_replace('/^( \* Version:[ \t]*).*$/m', '${1}' . $version, $t));
		$this->edit('includes/bootstrap.php', fn (string $t): string => str_replace("'1.0.0'", "'{$version}'", $t));
		$this->edit('readme.txt', fn (string $t): string => (string) preg_replace('/^(Stable tag:[ \t]*).*$/m', '${1}' . $version, $t));
		foreach ([ 'composer.lock' ] as $drop) {
			@unlink($this->artifact . '/' . $drop);
		}
	}

	private function edit(string $rel, callable $fn): void
	{
		file_put_contents($this->artifact . '/' . $rel, $fn((string) file_get_contents($this->artifact . '/' . $rel)));
	}

	/** @return array{0:int,1:string} */
	private function check(string $version = '2.3.4'): array
	{
		[ $rc, , $err ] = CommandRunner::run(new Command(), [ $this->tree->root, $this->artifact, '--version=' . $version ]);
		return [ $rc, $err ];
	}

	public function testAnArtifactBuiltFromHeadWithTheStampedVersionIsAuthentic(): void
	{
		$this->build();
		self::assertSame([ 0, '' ], $this->check());
	}

	public function testTamperedTrackedFileIsFoundByName(): void
	{
		$this->build();
		$this->edit('src/A.php', fn (string $t): string => $t . "// injected\nfunction evil() {}\n");
		[ $rc, $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString("the content of 'src/A.php' in the artifact does not match", $err);
	}

	public function testWrongOrMissingVersionStampIsNotACoveredTransformation(): void
	{
		$this->build('9.9.9');
		self::assertSame(1, $this->check('2.3.4')[0], 'the version in the artifact is not the declared version');
		self::assertSame(0, $this->check('9.9.9')[0]);
	}

	public function testCommentsThatWereNotStrippedAreADifference(): void
	{
		$this->build();
		file_put_contents($this->artifact . '/src/A.php', (string) shell_exec('git -C ' . escapeshellarg($this->tree->root) . ' show HEAD:src/A.php'));
		self::assertSame(1, $this->check()[0]);
	}

	public function testUntrackedFileIsAProvenanceFailureUnlessGenerated(): void
	{
		$this->build();
		mkdir($this->artifact . '/assets/js', 0700, true);
		file_put_contents($this->artifact . '/assets/js/app.js', 'built');
		file_put_contents($this->artifact . '/BUILD_INFO', 'x');
		mkdir($this->artifact . '/vendor/acme/lib', 0700, true);
		file_put_contents($this->artifact . '/vendor/acme/lib/L.php', '<?php');
		file_put_contents($this->artifact . '/vendor/autoload.php', '<?php');
		self::assertSame(0, $this->check()[0], 'generated files are allowed by the list and lock file');
		file_put_contents($this->artifact . '/stray.php', '<?php');
		mkdir($this->artifact . '/vendor/stray/dev', 0700, true);
		file_put_contents($this->artifact . '/vendor/stray/dev/T.php', '<?php');
		[ $rc, $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString("path 'stray.php' is not tracked in git", $err);
		self::assertStringContainsString("path 'vendor/stray/dev/T.php' is not tracked", $err);
	}

	public function testTrailingNewlinesAreNotCompared(): void
	{
		$this->build();
		file_put_contents($this->artifact . '/src/A.php', (string) file_get_contents($this->artifact . '/src/A.php') . "\n\n");
		self::assertSame(0, $this->check()[0]);
	}

	public function testSrcIsComparedWithTheScoperReprintWhenEnabled(): void
	{
		$shim = $this->tree->root . '/tools/vendor/bin';
		mkdir($shim, 0700, true);
		file_put_contents($shim . '/php-scoper', "#!/bin/sh\nfor a in \"\$@\"; do case \"\$a\" in --working-dir=*) in=\"\${a#--working-dir=}\";; --output-dir=*) out=\"\${a#--output-dir=}\";; esac; done\nmkdir -p \"\$out\" && cp -a \"\$in/src\" \"\$out/src\" && sed -i 's/^namespace Plathix;/namespace Prefix\\\\Plathix;/' \"\$out/src/A.php\"\n");
		chmod($shim . '/php-scoper', 0755);
		file_put_contents($this->tree->root . '/scoper.inc.php', '<?php return [];');
		mkdir($this->tree->root . '/vendor/enshrined', 0700, true);
		file_put_contents($this->tree->root . '/vendor/enshrined/x.php', '<?php');
		$this->zip([ 'scoper' => true ]);
		$this->build();
		self::assertSame(1, $this->check()[0], 'artifact was not processed through scoper — differs from the reprint');
		$this->edit('src/A.php', fn (string $t): string => str_replace('namespace Plathix;', 'namespace Prefix\\Plathix;', $t));
		self::assertSame([ 0, '' ], $this->check());
	}

	/**
	 * The version may live in a class under src/ (Free's `PluginPaths::VERSION`): the stamped version is
	 * a known transformation of that file even when src/ is compared with the scoper reprint; any other change is not.
	 */
	public function testTheVersionStampAtTheProfilesPlaceUnderScoperIsAuthentic(): void
	{
		$this->tree->placeVersion([ 'file' => 'src/PluginPaths.php', 'template' => "public const VERSION = '{version}';" ]);
		$this->tree->put('src/PluginPaths.php', "<?php\nnamespace Plathix;\nfinal class PluginPaths\n{\n\tpublic const VERSION = '1.0.0';\n}\n");
		$this->tree->put('includes/bootstrap.php', "<?php\n");
		Process::run([ 'git', '-C', $this->tree->root, 'add', 'src/PluginPaths.php', 'includes/bootstrap.php' ]);
		Process::run([ 'git', '-C', $this->tree->root, '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'place' ]);
		$shim = $this->tree->root . '/tools/vendor/bin';
		mkdir($shim, 0700, true);
		file_put_contents($shim . '/php-scoper', "#!/bin/sh\nfor a in \"\$@\"; do case \"\$a\" in --working-dir=*) in=\"\${a#--working-dir=}\";; --output-dir=*) out=\"\${a#--output-dir=}\";; esac; done\nmkdir -p \"\$out\" && cp -a \"\$in/src\" \"\$out/src\"\n");
		chmod($shim . '/php-scoper', 0755);
		file_put_contents($this->tree->root . '/scoper.inc.php', '<?php return [];');
		mkdir($this->tree->root . '/vendor/enshrined', 0700, true);
		file_put_contents($this->tree->root . '/vendor/enshrined/x.php', '<?php');
		$this->zip([ 'scoper' => true ]);
		$this->build();
		$this->edit('src/PluginPaths.php', fn (string $t): string => str_replace("'1.0.0'", "'2.3.4'", $t));
		self::assertSame([ 0, '' ], $this->check());

		$this->edit('src/PluginPaths.php', fn (string $t): string => str_replace('final class', 'class', $t));
		[ $rc, $err ] = $this->check();
		self::assertSame(1, $rc);
		self::assertStringContainsString("'src/PluginPaths.php'", $err);
	}

	public function testScoperEnabledButMissingMakesTheCheckImpossible(): void
	{
		$this->zip([ 'scoper' => true ]);
		$this->build();
		self::assertSame(2, $this->check()[0]);
	}

	public function testBadArgumentsMissingArtifactAndProfileAreRefused(): void
	{
		$codes   = [];
		$codes[] = CommandRunner::run(new Command(), explode(',', 'only-one'))[0];
		$codes[] = CommandRunner::run(new Command(), [ $this->tree->root, $this->dir . '/nope', '--version=1.0.0' ])[0];
		$codes[] = CommandRunner::run(new Command(), [ $this->tree->root, $this->artifact, '--version=1.0' ])[0];
		unlink($this->tree->root . '/bin/product-profile.json');
		$codes[] = CommandRunner::run(new Command(), [ $this->tree->root, $this->artifact, '--version=1.0.0' ])[0];
		self::assertSame([ 2, 2, 2, 2 ], $codes);
	}
}

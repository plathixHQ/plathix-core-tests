<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;
use Plathix\DevBin\Support\Process;

/**
 * Рабочая площадка, vendor, scoper, итоговое дерево и `BUILD_INFO` конвейера сборки. `composer` и `php-scoper` —
 * подставные программы, пишущие журнал вызовов и воспроизводящие нужные последствия; `rsync`, `zip`, git — настоящие.
 */
final class BuildZipVendorTest extends TestCase
{
	private PluginTree $tree;

	private string $shim;

	protected function setUp(): void
	{
		$this->tree = new PluginTree('plathix');
		$this->shim = sys_get_temp_dir() . '/plx-bzv-shim-' . bin2hex(random_bytes(4));
		mkdir($this->shim, 0700);
		$this->tree->put('plathix.php', "<?php\n/**\n * Plugin Name: T\n * Version:           1.0.0\n */\n");
		$this->tree->put('includes/bootstrap.php', "<?php\ndefine('PLATHIX_VERSION', '1.0.0');\n");
		$this->tree->put('readme.txt', "=== T ===\nStable tag: 1.0.0\n");
		$this->tree->put('src/A.php', "<?php\nnamespace Plathix;\nfinal class A {}\n");
		$this->tree->put('src/skip.map', 'map');
		$this->tree->put('composer.json', '{}');
		$this->tree->put('scoper.inc.php', '<?php return [];');
		$this->tree->put('tools/vendor/bin/php-scoper', "#!/bin/sh\nfor a in \"\$@\"; do case \"\$a\" in --working-dir=*) in=\"\${a#--working-dir=}\";; --output-dir=*) out=\"\${a#--output-dir=}\";; esac; done\necho \"scoper \$*\" >> \"\$CALLS\"\nmkdir -p \"\$out\" && cp -a \"\$in/src\" \"\$out/src\" && cp -a \"\$in/vendor\" \"\$out/vendor\" && sed -i 's/\"Acme\\\\\\\\Lib\\\\\\\\\"/\"Prefix\\\\\\\\Acme\\\\\\\\Lib\\\\\\\\\"/' \"\$out/vendor/acme/lib/composer.json\"\n");
		chmod($this->tree->root . '/tools/vendor/bin/php-scoper', 0755);
		file_put_contents($this->shim . '/composer', <<<'SH'
#!/bin/sh
echo "composer $*" >> "$CALLS"
[ "$COMPOSER_FAIL" = "1" ] && { echo "composer exploded" >&2; exit 1; }
for a in "$@"; do case "$a" in --working-dir=*) wd="${a#--working-dir=}";; esac; done
case "$1" in
install)
  mkdir -p "$wd/vendor/composer" "$wd/vendor/acme/lib"
  printf '<?php // autoload' > "$wd/vendor/autoload.php"
  printf '<?php class L {}' > "$wd/vendor/acme/lib/L.php"
  printf '{"autoload":{"psr-4":{"Acme\\\\Lib\\\\":"src/"}}}' > "$wd/vendor/acme/lib/composer.json"
  printf '{"packages":[{"name":"acme/lib","description":"Café","autoload":{"psr-4":{"Acme\\\\Lib\\\\":"src/"}}}]}' > "$wd/vendor/composer/installed.json" ;;
dump-autoload) touch "$wd/vendor/composer/autoload_dumped" ;;
esac
SH);
		chmod($this->shim . '/composer', 0755);
		$this->profile([]);
		Process::run([ 'git', '-C', $this->tree->root, 'init', '-q' ]);
		Process::run([ 'git', '-C', $this->tree->root, 'add', 'plathix.php', 'includes', 'readme.txt', 'src', 'composer.json', 'scoper.inc.php', 'uninstall.php' ]);
		Process::run([ 'git', '-C', $this->tree->root, '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'init' ]);
	}

	protected function tearDown(): void
	{
		$this->tree->remove();
		TempTree::remove($this->shim);
	}

	/** @param array<string,mixed> $override */
	private function profile(array $override): void
	{
		$this->tree->put('bin/build-profile.json', (string) json_encode($override + [
			'top_dir'      => 'plathix',
			'stage_prefix' => 'plx-bzv-test',
			'name'         => 'plathix-{build_version}{test_suffix}.zip',
			'latest'       => 'builds/latest-{kind}.zip',
			'excludes'     => [ '.git', 'tests', 'bin', 'builds', 'vendor', 'tools', 'scoper.inc.php', '*.zip' ],
			'steps'        => [
				'work-tree', 'stage', 'composer-install', 'scope-vendor',
				[ 'step' => 'assemble', 'excludes' => [ '*.map', 'composer.json' ], 'remove' => [ 'uninstall.php' ] ],
				'build-info', 'stamp-version', 'normalize-permissions',
			],
			'verify'       => [],
		]));
		$this->tree->put('bin/zip-profile.json', (string) json_encode([ 'dev_only_dirs' => [], 'build_only_paths' => [] ]));
	}

	/**
	 * @param array<string,string> $env
	 * @return array{0:int,1:array<string,string>,2:string}
	 */
	private function build(string $kind = 'test', array $env = []): array
	{
		[ $rc, $out, $err ] = CoreBin::run('build-zip', [ $this->tree->root, $kind ], array_merge([ 'PATH' => $this->shim . ':' . (string) getenv('PATH'), 'CALLS' => $this->shim . '/calls' ], $env));
		$report = [];
		foreach (explode("\n", trim($out)) as $line) {
			if (str_contains($line, '=')) {
				[ $k, $v ] = explode('=', $line, 2);
				$report[ $k ] = $v;
			}
		}
		return [ $rc, $report, $err ];
	}

	private function entry(string $zipPath, string $name): string
	{
		$zip = new \ZipArchive();
		$zip->open($zipPath);
		$text = $zip->getFromName($name);
		$zip->close();
		return $text === false ? '' : $text;
	}

	/** @return list<string> */
	private function calls(): array
	{
		return is_file($this->shim . '/calls') ? array_values(array_filter(explode("\n", (string) file_get_contents($this->shim . '/calls')))) : [];
	}

	public function testVendorIsInstalledScopedAndTheRegistryFollowsTheScopedManifests(): void
	{
		[ $rc, $r, $err ] = $this->build();
		self::assertSame(0, $rc, $err);
		$calls = $this->calls();
		self::assertStringContainsString('install', $calls[0]);
		self::assertStringContainsString('--no-dev --no-scripts --no-plugins -o', $calls[0]);
		self::assertStringStartsWith('scoper add-prefix', $calls[1]);
		self::assertStringContainsString('dump-autoload', $calls[2]);
		self::assertStringContainsString('--no-dev -o', $calls[2]);
		self::assertSame('<?php class L {}', $this->entry($r['OUT'], 'plathix/vendor/acme/lib/L.php'));
		$registry = $this->entry($r['OUT'], 'plathix/vendor/composer/installed.json');
		self::assertStringContainsString('"Prefix\\\\Acme\\\\Lib\\\\": "src/"', $registry, 'реестр взял autoload из манифеста после scoper');
		self::assertStringContainsString("\n    \"packages\": [", $registry, 'четыре пробела, как у json_encode(JSON_PRETTY_PRINT)');
		self::assertStringContainsString('Caf\\u00e9', $registry, 'не-ASCII экранирован, как в PHP');
		self::assertStringNotContainsString('Café', $registry);
		self::assertStringContainsString('autoload_dumped', (string) shell_exec('unzip -l ' . escapeshellarg($r['OUT'])));
	}

	public function testAssembleAppliesExcludesAndRemovals(): void
	{
		[ , $r ] = $this->build();
		self::assertSame('', $this->entry($r['OUT'], 'plathix/src/skip.map'));
		self::assertSame('', $this->entry($r['OUT'], 'plathix/composer.json'));
		self::assertSame('', $this->entry($r['OUT'], 'plathix/uninstall.php'));
		self::assertNotSame('', $this->entry($r['OUT'], 'plathix/src/A.php'));
	}

	public function testBuildInfoDescribesTheCommitAndAReleaseRefusesADirtyTree(): void
	{
		$commit = trim(Process::run([ 'git', '-C', $this->tree->root, 'rev-parse', 'HEAD' ])['output']);
		[ , $r ] = $this->build();
		$info = $this->entry($r['OUT'], 'plathix/BUILD_INFO');
		self::assertStringContainsString("commit={$commit}\ndirty=false\nbuilt_at=", $info);
		self::assertStringContainsString('source_root=', $info);
		self::assertStringContainsString('branch=', $info);
		file_put_contents($this->tree->root . '/src/A.php', "<?php\n// changed\n");
		[ $rc, , $err ] = $this->build('release');
		self::assertSame(1, $rc);
		self::assertStringContainsString('working tree is dirty', $err);
		sleep(1); // имя артефакта несёт секунды сборки и не перезаписывается
		[ , $dirty ] = $this->build('test');
		self::assertStringContainsString('dirty=true', $this->entry($dirty['OUT'], 'plathix/BUILD_INFO'));
	}

	public function testReleaseBuildInfoHasNoSourcePathOrBranch(): void
	{
		[ , $r ] = $this->build('release');
		$info = $this->entry($r['OUT'], 'plathix/BUILD_INFO');
		self::assertStringNotContainsString('source_root=', $info);
		self::assertStringNotContainsString('branch=', $info);
	}

	public function testMissingScoperAndFailingComposerStopTheBuildWithTheirLogs(): void
	{
		[ $rc, , $err ] = $this->build('test', [ 'COMPOSER_FAIL' => '1' ]);
		self::assertSame(1, $rc);
		self::assertStringContainsString('composer install (runtime vendor) failed', $err);
		self::assertStringContainsString('composer exploded', $err);
		unlink($this->tree->root . '/tools/vendor/bin/php-scoper');
		[ $rc, , $err ] = $this->build();
		self::assertSame(1, $rc);
		self::assertStringContainsString('vendor isolation is impossible', $err);
		foreach (glob(sys_get_temp_dir() . '/plx-bzv-test.*') ?: [] as $left) {
			TempTree::remove($left);
		}
	}
}

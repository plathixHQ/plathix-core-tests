<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Freshness gate for bundled libraries. `npm` and `gh` are replaced with stubs returning “latest” versions from the environment;
 * versions are “committed” in the fixture repository.
 */
final class CheckLibraryFreshnessTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/plx-fresh-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/repo/vendor/composer', 0700, true);
		mkdir($this->dir . '/stub');
		file_put_contents($this->dir . '/repo/package.json', '{"dependencies":{"alpinejs":"^3.14.1"}}');
		file_put_contents($this->dir . '/repo/pnpm-lock.yaml', "  alpinejs@3.14.1:\n    dependencies:\n      '@vue/reactivity': 3.1.5\n");
		file_put_contents($this->dir . '/repo/vendor/composer/installed.json', (string) json_encode([ 'packages' => [
			[ 'name' => 'woocommerce/action-scheduler', 'version' => 'v3.9.3' ],
			[ 'name' => 'enshrined/svg-sanitize', 'version' => '0.22.0' ],
			[ 'name' => 'other/pkg', 'version' => '1.0.0' ],
		] ]));
		file_put_contents($this->dir . '/stub/npm', "#!/bin/sh\n[ \"\$NPM_FAIL\" = 1 ] && exit 1\ncase \"\$2\" in alpinejs) echo \"\$LATEST_ALPINE\";; @vue/reactivity) echo \"\$LATEST_VUE\";; esac\n");
		file_put_contents($this->dir . '/stub/gh', "#!/bin/sh\n[ \"\$GH_FAIL\" = 1 ] && exit 1\ncase \"\$2\" in *action-scheduler*) echo \"\$LATEST_SCHEDULER\";; *svg-sanitizer*) echo \"\$LATEST_SVG\";; esac\n");
		chmod($this->dir . '/stub/npm', 0755);
		chmod($this->dir . '/stub/gh', 0755);
	}

	protected function tearDown(): void
	{
		TempTree::remove($this->dir);
	}

	/**
	 * @param array<string,string> $latest
	 * @return array{0:int,1:string,2:string}
	 */
	private function check(array $latest = []): array
	{
		$env = array_merge([ 'LATEST_ALPINE' => '3.14.1', 'LATEST_VUE' => '3.1.5', 'LATEST_SCHEDULER' => 'v3.9.3', 'LATEST_SVG' => '0.22.0', 'PATH' => $this->dir . '/stub:' . (string) getenv('PATH') ], $latest);
		return CoreBin::run('check-library-freshness', [ $this->dir . '/repo' ], $env);
	}

	public function testEverythingCurrentPasses(): void
	{
		[ $rc, $out ] = $this->check();
		self::assertSame(0, $rc);
		self::assertStringContainsString('OK: alpinejs committed=3.14.1', $out);
		self::assertStringContainsString('OK: @vue/reactivity committed=3.1.5', $out);
		self::assertStringContainsString('OK: woocommerce/action-scheduler committed=3.9.3', $out);
		self::assertStringContainsString('PASS: all checked libraries are current.', $out);
	}

	public function testOutdatedLibraryFailsForEachSource(): void
	{
		foreach ([ [ 'LATEST_ALPINE', '3.15.0', 'alpinejs' ], [ 'LATEST_VUE', '3.5.0', '@vue/reactivity' ], [ 'LATEST_SCHEDULER', 'v3.10.0', 'woocommerce/action-scheduler' ], [ 'LATEST_SVG', '0.23.0', 'enshrined/svg-sanitize' ] ] as [ $key, $value, $label ]) {
			[ $rc, $out, $err ] = $this->check([ $key => $value ]);
			self::assertSame(1, $rc, $label);
			self::assertStringContainsString("STALE: {$label} committed=", $out);
			self::assertStringContainsString('FAIL: at least one bundled library is behind the latest version', $err);
		}
	}

	public function testUnknownLatestIsAWarningNotAFailure(): void
	{
		[ $rc, , $err ] = $this->check([ 'NPM_FAIL' => '1', 'GH_FAIL' => '1' ]);
		self::assertSame(0, $rc);
		self::assertStringContainsString('WARN: failed to get latest for alpinejs from the npm registry', $err);
		self::assertStringContainsString('WARN: failed to get the latest release for enshrined/svg-sanitize from GitHub', $err);
	}

	public function testLibrariesThatAreNotCommittedAreSkipped(): void
	{
		unlink($this->dir . '/repo/package.json');
		unlink($this->dir . '/repo/pnpm-lock.yaml');
		[ $rc, $out ] = $this->check([ 'LATEST_ALPINE' => '9.9.9' ]);
		self::assertSame(0, $rc);
		self::assertStringNotContainsString('alpinejs', $out);
		self::assertStringContainsString('woocommerce/action-scheduler', $out);
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * JS/CSS checks for core-bin, migrated from Canon (style zone, CSS orphans, manifest-based WCAG contrast and literal debt,
 * JS coverage, admin-ui markup ownership, skipped e2e tests, CLI runtime contrast scan):
 * green on a clean tree, red with the location named when a violation is introduced. The product root is the working directory.
 */
final class JsChecksTest extends TestCase
{
	private PluginTree $tree;

	protected function setUp(): void
	{
		$this->tree = new PluginTree('plathix');
		$this->tree->put('webpack.config.js', "module.exports = { entry: { app: './resources/js/app.js' } };\n");
		$this->tree->put('resources/js/app.js', "import '../css/app.css';\ndocument.body.classList.add('plathix-card');\n");
		$this->tree->put('resources/css/app.css', ".plathix-card { color: #1d2327; }\n");
		$this->tree->put('resources/css/plathix.css', ":root { --plathix-text: #1d2327; --plathix-bg: #ffffff; --plathix-faint: #f0f0f1; }\n");
		$this->tree->put('bin/check-css-class-orphans.config.js', "module.exports = { KNOWN_NON_VISUAL_MARKERS: {}, extraCssDirs: () => [] };\n");
		$this->tree->put('bin/css-contrast-manifest.json', (string) json_encode([
			'pairs' => [ [ 'owner' => 'resources/css/plathix.css', 'foreground' => '--plathix-text', 'background' => '--plathix-bg', 'minRatio' => 4.5, 'note' => 'body' ] ],
		]));
	}

	protected function tearDown(): void
	{
		$this->tree->remove();
	}

	/** @return array{0:int,1:string,2:string} */
	private function check(string $script, string ...$args): array
	{
		return CoreBin::run($script, array_values($args), [], $this->tree->root);
	}

	public function testStyleZoneFollowsTheImportGraphFromTheProductRoot(): void
	{
		[ $rc, $out ] = $this->check('style-zone');
		self::assertSame(0, $rc);
		self::assertSame("resources/css/app.css\n", $out);
		[ , $all ] = $this->check('style-zone', '--all');
		self::assertSame("resources/css/app.css\nresources/css/plathix.css\n", $all);
	}

	public function testAClassWithoutACssRuleIsAnOrphanUnlessTheProductAllowsIt(): void
	{
		self::assertSame(0, $this->check('check-css-class-orphans')[0]);
		$this->tree->put('resources/js/app.js', "import '../css/app.css';\ndocument.body.classList.add('plathix-card');\ndocument.body.classList.add('plathix-ghost');\n");
		[ $rc, $out, $err ] = $this->check('check-css-class-orphans');
		self::assertSame(1, $rc);
		self::assertStringContainsString('plathix-ghost', $out . $err);
		$this->tree->put('bin/check-css-class-orphans.config.js', "module.exports = { KNOWN_NON_VISUAL_MARKERS: { 'plathix-ghost': 'a scoping class without a visual of its own' }, extraCssDirs: () => [] };\n");
		self::assertSame(0, $this->check('check-css-class-orphans')[0], 'exception — product data');
	}

	public function testAManifestPairBelowItsRatioIsRedAndTheDictionaryComesFromTheManifest(): void
	{
		[ $rc, , $err ] = $this->check('check-css-contrast-manifest');
		self::assertSame(0, $rc, $err);
		$this->tree->put('bin/css-contrast-manifest.json', (string) json_encode([
			'pairs' => [ [ 'owner' => 'resources/css/plathix.css', 'foreground' => '--plathix-faint', 'background' => '--plathix-bg', 'minRatio' => 4.5, 'note' => 'too faint' ] ],
		]));
		[ $rc, $out, $err ] = $this->check('check-css-contrast-manifest');
		self::assertSame(1, $rc);
		self::assertStringContainsString('--plathix-faint', $out . $err);
		$this->tree->put('tokens/other.css', ":root { --plathix-faint: #000000; --plathix-bg: #ffffff; }\n");
		$this->tree->put('bin/css-contrast-manifest.json', (string) json_encode([
			'dictionary' => 'tokens/other.css',
			'pairs'      => [ [ 'owner' => 'tokens/other.css', 'foreground' => '--plathix-faint', 'background' => '--plathix-bg', 'minRatio' => 4.5, 'note' => 'dark now' ] ],
		]));
		self::assertSame(0, $this->check('check-css-contrast-manifest')[0], 'dictionary from the manifest dictionary field');
	}

	public function testSkippedE2eTestsAboveTheBaselineAreRedAndBadInputIsNotClean(): void
	{
		$this->tree->put('report.json', (string) json_encode([ 'suites' => [], 'stats' => [ 'skipped' => 2 ] ]));
		self::assertSame(0, $this->check('check-e2e-skipped-count', 'report.json', '--baseline', '2')[0]);
		[ $rc, $out, $err ] = $this->check('check-e2e-skipped-count', 'report.json', '--baseline', '1');
		self::assertSame(1, $rc);
		self::assertStringContainsString('2 skipped tests, baseline is 1', $out . $err);
		$this->tree->put('bad.json', '{');
		self::assertSame(1, $this->check('check-e2e-skipped-count', 'bad.json', '--baseline', '0')[0]);
		self::assertSame(1, $this->check('check-e2e-skipped-count', 'report.json', '--baseline', 'x')[0]);
	}

	public function testARuntimeJsFileUnreachableFromTheEntriesIsRed(): void
	{
		[ $rc, , $err ] = $this->check('check-js-coverage');
		self::assertSame(0, $rc, $err);
		$this->tree->put('resources/js/lost.js', "export const lost = 1;\n");
		[ $rc, $out, $err ] = $this->check('check-js-coverage');
		self::assertSame(1, $rc);
		self::assertStringContainsString('lost.js', $out . $err);
		$this->tree->put('resources/js/app.js', "import '../css/app.css';\nimport './lost.js';\ndocument.body.classList.add('plathix-card');\n");
		self::assertSame(0, $this->check('check-js-coverage')[0], 'imported file is covered');
	}

	public function testLiteralColorsAboveTheBaselineAreRed(): void
	{
		self::assertSame(0, $this->check('check-css-contrast-debt', '--baseline', '1')[0]);
		[ $rc, $out, $err ] = $this->check('check-css-contrast-debt', '--baseline', '0');
		self::assertSame(1, $rc);
		self::assertStringContainsString('resources/css/app.css', $out . $err);
		self::assertSame(1, $this->check('check-css-contrast-debt')[0], 'without a threshold — not clean');
	}

	public function testAnAdminUiSelectorMissingFromTheMarkupIsRedAndNamed(): void
	{
		$this->tree->put('resources/js/admin-ui/panel.js', "document.getElementById('plathix-nowhere');\n");
		[ $rc, $out, $err ] = $this->check('check-admin-ui-markup-ownership');
		self::assertSame(1, $rc);
		self::assertStringContainsString('plathix-nowhere', $out . $err);
		$this->tree->put('views/panel.php', "<div id=\"plathix-nowhere\"></div>\n");
		[ $rc, , $err ] = $this->check('check-admin-ui-markup-ownership');
		self::assertSame(0, $rc, $err);
	}

	public function testTheRuntimeContrastScanRefusesBadArgumentsAndAMissingBrowserExplicitly(): void
	{
		self::assertSame(0, $this->check('wcag-contrast-scan', '--help')[0]);
		foreach ([
			'base-url is required' => [],
			'not a valid URL'      => [ '--base-url', 'not a url' ],
			'must be http'         => [ '--base-url', 'file:///etc/passwd' ],
			'mutually exclusive'   => [ '--base-url', 'http://localhost:8888', '--login', '--auth-state', '/tmp/x.json' ],
			'NO_DEP'               => [ '--base-url', 'http://127.0.0.1:1' ],
		] as $message => $args) {
			[ $rc, $out, $err ] = $this->check('wcag-contrast-scan', ...$args);
			self::assertNotSame(0, $rc, $message);
			self::assertStringContainsString($message, $out . $err);
			self::assertStringNotContainsString('at Object.<anonymous>', $out . $err, 'message, not a stack');
		}
	}
}

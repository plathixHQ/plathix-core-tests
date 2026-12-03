<?php

declare(strict_types=1);

namespace Plathix\DevBin\Tests;

use PHPUnit\Framework\TestCase;

/**
 * JS/CSS-проверки core-bin, перенесённые из Canon (зона стилей, сироты CSS, WCAG-контраст по манифесту, пропуски e2e):
 * на чистом дереве — зелёные, на подсаженном нарушении — красные с названием места. Корень продукта — рабочий каталог.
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
		self::assertSame(0, $this->check('check-css-class-orphans')[0], 'исключение — данные продукта');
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
		self::assertSame(0, $this->check('check-css-contrast-manifest')[0], 'словарь из поля dictionary манифеста');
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
}

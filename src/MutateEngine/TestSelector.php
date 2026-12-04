<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

/** Select tests by class dependencies: a mutant is initially run only against tests referencing the class and its dependents. */
final class TestSelector
{
	/** @return array<string,true> short class/function names occurring in the PHP file (tokens) */
	public static function referencedNames(string $file): array
	{
		$names = [];
		foreach (token_get_all((string) file_get_contents($file)) as $t) {
			if (is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
				$parts = explode('\\', $t[1]);
				$names[end($parts)] = true;
			}
		}
		return $names;
	}

	/** @return list<string> short names of types declared in the file */
	public static function declaredTypes(string $file): array
	{
		$out    = [];
		$tokens = token_get_all((string) file_get_contents($file));
		$count  = count($tokens);
		for ($i = 0; $i < $count; $i++) {
			if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
				for ($j = $i + 1; $j < $count; $j++) {
					if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
						$out[] = $tokens[$j][1];
						break;
					}
					if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
						continue;
					}
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Index of dependent src classes and test references.
	 *
	 * @return array{0:array<string,array<string,true>>,1:array<string,array<string,true>>} [name → dependent types, test file → names]
	 */
	public static function buildIndex(string $copy): array
	{
		$dependents = []; // short name => [short names of types that reference it]
		foreach (Scope::files($copy, 'src') as $rel) {
			$types = self::declaredTypes($copy . '/' . $rel);
			if ($types === []) {
				continue;
			}
			foreach (self::referencedNames($copy . '/' . $rel) as $name => $_) {
				foreach ($types as $type) {
					if ($type !== $name) {
						$dependents[$name][$type] = true;
					}
				}
			}
		}
		$tests = []; // relative path => names
		$it    = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($copy . '/tests', \FilesystemIterator::SKIP_DOTS));
		foreach ($it as $file) {
			if ($file->isFile() && $file->getExtension() === 'php' && str_ends_with($file->getFilename(), 'Test.php') && !str_contains($file->getPathname(), '/e2e/')) {
				$tests[ltrim(substr($file->getPathname(), strlen($copy)), '/')] = self::referencedNames($file->getPathname());
			}
		}
		return [$dependents, $tests];
	}

	/**
	 * @param  array<string,array<string,true>> $dependents
	 * @param  array<string,array<string,true>> $tests
	 * @return list<string>|null test files for mutating the class or null — full run
	 */
	public static function select(string $class, array $dependents, array $tests, int $depth): ?array
	{
		$closure  = [$class => true];
		$frontier = [$class];
		for ($d = 0; $d < $depth; $d++) {
			$next = [];
			foreach ($frontier as $c) {
				foreach (array_keys($dependents[$c] ?? []) as $dep) {
					if (!isset($closure[$dep])) {
						$closure[$dep] = true;
						$next[]        = $dep;
					}
				}
			}
			$frontier = $next;
		}
		$picked = [];
		foreach ($tests as $rel => $names) {
			if (array_intersect_key($closure, $names) !== []) {
				$picked[] = $rel;
			}
		}
		if ($picked === [] || count($picked) > 0.6 * max(1, count($tests))) {
			return null;
		}
		sort($picked);
		return $picked;
	}

	/**
	 * PHPUnit config with selected test files.
	 *
	 * @param  list<string> $picked
	 * @return array{0:string,1:string,2:string}|null [config filename in the copy, original XML, selected XML]
	 */
	public static function selectionConfig(string $copy, string $testCmd, array $picked): ?array
	{
		$candidates = preg_match('/(?:^|\s)-c\s+(\S+)/', $testCmd, $m) ? [$m[1]] : ['phpunit.xml', 'phpunit.xml.dist'];
		foreach ($candidates as $cfg) {
			if (is_file($copy . '/' . $cfg)) {
				$xml   = (string) file_get_contents($copy . '/' . $cfg);
				$files = '';
				foreach ($picked as $f) {
					$files .= '<file>' . htmlspecialchars($f, ENT_XML1) . '</file>';
				}
				$new = preg_replace('~<testsuites>.*?</testsuites>~s', '<testsuites><testsuite name="selected">' . $files . '</testsuite></testsuites>', $xml, 1, $replaced);
				return ($replaced === 1 && $new !== null) ? [$cfg, $xml, $new] : null;
			}
		}
		return null;
	}
}

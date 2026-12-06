<?php

declare(strict_types=1);

namespace Plathix\DevBin\WpCliCommands;

/**
 * Independent extraction of “class, method, subcommand name” from PHP source.
 *
 * Intentionally independent: it does NOT call the ZIP-building code that strips comments; otherwise the stripper would
 * be checking itself. The rule is the same as in WP-CLI itself: `WP_CLI::add_command()` registrations plus the
 * `@subcommand` tag in the docblock (the subcommand name is the tag, otherwise the method name; only public methods
 * become subcommands).
 *
 * Registration forms: `new Class()` — the entire class; `[ new Class(), 'method' ]` — one method; `$variable`,
 * previously assigned in the same file as `$name = new Class(`.
 */
final class Resolver
{
	/**
	 * @return array{lines:list<string>,warnings:list<string>} alphabetized “Class::method=subcommand” lines and warnings
	 * @throws \RuntimeException root is not a directory
	 */
	public function resolve(string $root): array
	{
		$root = rtrim($root, '/');
		if (! is_dir($root)) {
			throw new \RuntimeException('not a directory: ' . $root);
		}
		$files    = $this->phpFiles($root);
		$owners   = $this->owners($files);
		$results  = [];
		$warnings = [];
		foreach ($owners as $class => $methods) {
			$classFile = null;
			foreach ($files as $file) {
				$src = (string) file_get_contents($file);
				if (preg_match('/\bclass\s+' . preg_quote($class, '/') . '\b/', $src) === 1) {
					$classFile = $src;
					break;
				}
			}
			if ($classFile === null) {
				$warnings[] = 'class ' . $class . ' not found in tree';
				continue;
			}
			array_push($results, ...$this->subcommands($class, $methods, $classFile));
		}
		sort($results, SORT_STRING);
		return [ 'lines' => $results, 'warnings' => $warnings ];
	}

	/**
	 * @return list<string>
	 */
	private function phpFiles(string $root): array
	{
		$out = [];
		$it  = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
		foreach ($it as $file) {
			if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
				$out[] = $file->getPathname();
			}
		}
		sort($out, SORT_STRING);
		return $out;
	}

	/**
	 * @param  list<string> $files
	 * @return array<string,string|list<string>> class → '*' (the entire class) or a list of methods
	 */
	private function owners(array $files): array
	{
		$owners = [];
		foreach ($files as $path) {
			$src = (string) file_get_contents($path);
			if (! str_contains($src, 'WP_CLI::add_command')) {
				continue;
			}
			$varClass = [];
			if (preg_match_all('/\$(\w+)\s*=\s*new\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $src, $m, PREG_SET_ORDER) > 0) {
				foreach ($m as $hit) {
					$varClass[ $hit[1] ] = $hit[2];
				}
			}
			if (preg_match_all('/WP_CLI::add_command\(\s*[\'"][^\'"]+[\'"]\s*,\s*(.+?)\s*\)\s*;/s', $src, $matches, PREG_SET_ORDER) === 0) {
				continue;
			}
			foreach ($matches as $hit) {
				$expr = trim($hit[1]);
				if (preg_match('/^\[\s*new\s+([A-Za-z_][A-Za-z0-9_]*)\s*\([^)]*\)\s*,\s*[\'"](\w+)[\'"]\s*\]$/', $expr, $mm) === 1) {
					if (( $owners[ $mm[1] ] ?? null ) !== '*') {
						$owners[ $mm[1] ]   = is_array($owners[ $mm[1] ] ?? null) ? $owners[ $mm[1] ] : [];
						$owners[ $mm[1] ][] = $mm[2];
					}
				} elseif (preg_match('/^new\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $expr, $mm) === 1) {
					$owners[ $mm[1] ] = '*';
				} elseif (preg_match('/^\$(\w+)$/', $expr, $mm) === 1 && isset($varClass[ $mm[1] ])) {
					$owners[ $varClass[ $mm[1] ] ] = '*';
				}
			}
		}
		return $owners;
	}

	/**
	 * @param  string|list<string> $methods
	 * @return list<string>
	 */
	private function subcommands(string $class, string|array $methods, string $src): array
	{
		$tokens   = token_get_all($src);
		$count    = count($tokens);
		$doc      = null;
		$public   = false;
		$hidden   = false;
		$results  = [];
		for ($i = 0; $i < $count; ++$i) {
			$tok = $tokens[ $i ];
			if (is_array($tok) && $tok[0] === T_DOC_COMMENT) {
				$doc    = $tok[1];
				$public = false;
				$hidden = false;
				continue;
			}
			if (is_array($tok) && $tok[0] === T_PUBLIC) {
				$public = true;
			} elseif (is_array($tok) && in_array($tok[0], [ T_PRIVATE, T_PROTECTED ], true)) {
				$hidden = true;
			} elseif (is_array($tok) && $tok[0] === T_FUNCTION) {
				// WP-CLI makes only public methods subcommands; a method without explicit `public` is excluded here, not guessed.
				$isPublic = $public && ! $hidden;
				$public   = false;
				$hidden   = false;
				if (! $isPublic) {
					continue;
				}
				for ($j = $i + 1; $j < $count; ++$j) {
					if (is_array($tokens[ $j ]) && $tokens[ $j ][0] === T_STRING) {
						$method = $tokens[ $j ][1];
						if ($method === '__construct') {
							break;
						}
						if ($methods === '*' || in_array($method, (array) $methods, true)) {
							$name = $method;
							if ($doc !== null && preg_match('/@subcommand\s+([A-Za-z0-9_-]+)/', $doc, $sm) === 1) {
								$name = $sm[1];
							}
							$results[] = $class . '::' . $method . '=' . $name;
						}
						break;
					}
				}
			}
			// The docblock is cleared by any token other than a modifier chain, so a method is not assigned another method's docblock.
			if (! ( is_array($tok) && in_array($tok[0], [ T_PUBLIC, T_PRIVATE, T_PROTECTED, T_STATIC, T_FUNCTION, T_WHITESPACE ], true) )) {
				$doc = null;
			}
		}
		return $results;
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

use Plathix\DevBin\Support\PluginContext;

/** Parsed and validated command-line arguments. */
final class Options
{
	/** Virtual-memory cap (KB) for the test command of every mutant: a mutant is deliberately broken code. */
	public const DEFAULT_MEMORY_KB = 10485760;

	public function __construct(
		public readonly string $root,
		public readonly string $scope,
		public readonly ?string $functions,
		public readonly ?string $out,
		public readonly string $base,
		public readonly string $paths,
		public readonly string $skipParams,
		public readonly ?string $skipTests,
		public readonly ?string $testCmd,
		public readonly int $timeout,
		public readonly ?int $maxMutants,
		public readonly string $select,
		public readonly int $selectDepth,
		public readonly string $mode,
		public readonly ?string $json,
		public readonly ?string $exclusions,
		public readonly bool $list,
		public readonly bool $keepCopy,
		public readonly bool $skipBaseline,
		/** @var list<string> paths (files or directories) left out of the scope; the profile's, never set with --paths */
		public readonly array $exclude = [],
		public readonly int $memoryKb = self::DEFAULT_MEMORY_KB,
		/** `<Class>=<expression>`: the product's own instance for the `own` mutation; checked by {@see OwnInstance::parse()} */
		public readonly ?string $ownInstance = null,
	) {
	}

	/**
	 * @param  list<string> $argv
	 * @throws CannotRun
	 */
	public static function parse(array $argv): self
	{
		$root  = null;
		$opt   = [
			'scope' => null, 'functions' => null, 'out' => null, 'base' => 'origin/main',
			'paths' => null, 'memory-kb' => (string) self::DEFAULT_MEMORY_KB,
			'skip-params' => 'taxonomy', 'skip-tests' => null, 'test-cmd' => null, 'timeout' => '180', 'max-mutants' => null, 'select' => 'none', 'select-depth' => '2', 'mode' => 'block', 'json' => null, 'exclusions' => null,
			'own-instance' => null,
		];
		$flags = ['list' => false, 'keep-copy' => false, 'skip-baseline' => false];
		while ($argv) {
			$arg = array_shift($argv);
			if (str_starts_with($arg, '--')) {
				$name = substr($arg, 2);
				if (array_key_exists($name, $flags)) {
					$flags[$name] = true;
				} elseif (array_key_exists($name, $opt)) {
					$value = array_shift($argv);
					if ($value === null) {
						throw new CannotRun("--{$name} requires a value");
					}
					$opt[$name] = $value;
				} else {
					throw new CannotRun("unknown option {$arg}");
				}
			} elseif ($root === null) {
				$root = $arg;
			} else {
				throw new CannotRun("unexpected argument {$arg}");
			}
		}
		if ($root === null || !is_dir($root)) {
			throw new CannotRun('<free-root> is required — must be an existing directory');
		}
		$root = rtrim((string) realpath($root), '/');
		if (!in_array($opt['mode'], ['block', 'report'], true)) {
			throw new CannotRun('--mode: block | report');
		}
		if (!in_array($opt['scope'], ['changed', 'pro-called', 'all'], true)) {
			throw new CannotRun('--scope is required: changed | pro-called | all');
		}
		if ($opt['scope'] === 'pro-called' && $opt['functions'] === null) {
			throw new CannotRun('--scope pro-called requires --functions <file> (the PRO side builds the list)');
		}
		if (preg_match('/^[1-9][0-9]*$/', (string) $opt['memory-kb']) !== 1) {
			throw new CannotRun('--memory-kb: a positive integer (kilobytes)');
		}
		// Which directories hold the product's code is the product's own declaration, not the tool's list: --paths overrides it.
		[$paths, $exclude] = $opt['paths'] !== null ? [(string) $opt['paths'], []] : self::fromProduct($root);
		return new self(
			$root,
			(string) $opt['scope'],
			$opt['functions'],
			$opt['out'],
			(string) $opt['base'],
			$paths,
			(string) $opt['skip-params'],
			$opt['skip-tests'],
			$opt['test-cmd'],
			(int) $opt['timeout'],
			$opt['max-mutants'] !== null ? (int) $opt['max-mutants'] : null,
			(string) $opt['select'],
			(int) $opt['select-depth'],
			(string) $opt['mode'],
			$opt['json'],
			$opt['exclusions'],
			$flags['list'],
			$flags['keep-copy'],
			$flags['skip-baseline'],
			$exclude,
			(int) $opt['memory-kb'],
			$opt['own-instance'],
		);
	}

	/**
	 * The scope of every mode is the product's own PHP: the PSR-4 roots of its composer.json minus what its package profile
	 * (`zip-profile.json`, `dev_only_dirs`) says never ships. Both facts are the product's own, already used by its autoloader and
	 * its release build, so the engine keeps no list of directories and has no second place that could disagree with them.
	 *
	 * @return array{0:string,1:list<string>} comma-separated paths and the paths left out
	 * @throws CannotRun the product does not declare PHP directories: they are never guessed
	 */
	private static function fromProduct(string $root): array
	{
		try {
			$context = PluginContext::detect($root);
		} catch (\RuntimeException $e) {
			throw new CannotRun('no --paths and the product cannot be read: ' . $e->getMessage());
		}
		if ($context->autoloadDirs === []) {
			throw new CannotRun('no --paths and composer.json of the product has no autoload.psr-4 directories');
		}
		$devOnly = array_values(array_filter(array_map(static fn ($p): string => is_string($p) ? trim($p, '/ ') : '', (array) ($context->zip['dev_only_dirs'] ?? [])), static fn (string $p): bool => $p !== ''));
		return [implode(',', $context->autoloadDirs), $devOnly];
	}

	/** @return list<string> */
	public function skipParamNames(): array
	{
		return array_values(array_filter(array_map('trim', explode(',', $this->skipParams))));
	}
}

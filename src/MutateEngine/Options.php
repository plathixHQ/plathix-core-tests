<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

/** Parsed and validated command-line arguments. */
final class Options
{
	private const DEFAULT_PATHS = 'src/Core,src/Infrastructure,src/User,src/Contracts,src/PublicApi,src/Helpers,src/Svg,src/Loader.php';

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
			'paths' => self::DEFAULT_PATHS,
			'skip-params' => 'taxonomy', 'skip-tests' => null, 'test-cmd' => null, 'timeout' => '180', 'max-mutants' => null, 'select' => 'none', 'select-depth' => '2', 'mode' => 'block', 'json' => null, 'exclusions' => null,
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
		return new self(
			$root,
			(string) $opt['scope'],
			$opt['functions'],
			$opt['out'],
			(string) $opt['base'],
			(string) $opt['paths'],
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
		);
	}

	/** @return list<string> */
	public function skipParamNames(): array
	{
		return array_values(array_filter(array_map('trim', explode(',', $this->skipParams))));
	}
}

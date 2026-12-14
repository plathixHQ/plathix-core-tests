<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;

/** Mutation plan: functions from scope → list of changes; then exclusions and --max-mutants. */
final class Planner
{
	private MutationBuilder $builder;

	/** @throws CannotRun an `--own-instance` value that is not `<Class>=<expression>` */
	public function __construct(private Options $o, private Parser $parser)
	{
		$own           = $o->ownInstance !== null ? OwnInstance::parse($o->ownInstance, $parser) : null;
		$this->builder = new MutationBuilder($o->skipParamNames(), $own);
	}

	/** @return list<string> the functions `@mutation-skip` left out, with their reasons (after plan()) */
	public function skipped(): array
	{
		return $this->builder->skipped();
	}

	/**
	 * @return array{0:list<array<string,mixed>>,1:list<array{row:array<string,mixed>,reason:string,approved_by:string}>} plan and excluded mutations
	 * @throws CannotRun
	 */
	public function plan(): array
	{
		$wanted     = $this->loadWanted();
		$files      = Scope::files($this->o->root, $this->o->paths, $this->o->exclude);
		$allFiles   = $files;
		$changed    = null;
		if ($this->o->scope === 'changed') {
			$changed = Scope::changedRanges($this->o);
			$files   = array_values(array_filter($files, static fn (string $f): bool => isset($changed[$f])));
		}

		$plan = [];
		foreach ($files as $rel) {
			[$code, $functions] = $this->parseFile($rel);
			foreach ($functions as $f) {
				if ($wanted !== null && !isset($wanted[$f['name']])) {
					continue;
				}
				if ($changed !== null && !$this->touchesChange($changed[$rel], $f['node'])) {
					continue;
				}
				foreach ($this->builder->build($f['node'], $code, $f['name']) as $m) {
					$plan[] = ['file' => $rel, 'name' => $f['name']] + $m;
				}
			}
		}
		$excluded = [];
		if ($this->o->exclusions !== null) {
			$entries = Exclusions::load($this->o->exclusions);
			Exclusions::verifyCurrent($entries, $this->existingMutations($allFiles));
			[$plan, $excluded] = Exclusions::split($plan, $entries);
		}
		if ($this->o->maxMutants !== null) {
			$plan = array_slice($plan, 0, $this->o->maxMutants);
		}
		if ($wanted !== null && $plan === []) {
			throw new CannotRun('no function from --functions found in scope — the list or paths are incorrect', false);
		}
		return [$plan, $excluded];
	}

	/**
	 * @return array<string,true>|null ['Fqcn::method' => true] without a leading slash
	 * @throws CannotRun
	 */
	private function loadWanted(): ?array
	{
		if ($this->o->functions === null) {
			return null;
		}
		if (!is_file($this->o->functions)) {
			throw new CannotRun("--functions: file not found: {$this->o->functions}");
		}
		$wanted = [];
		foreach ((array) file($this->o->functions, FILE_IGNORE_NEW_LINES) as $line) {
			$line = trim((string) $line);
			if ($line !== '' && $line[0] !== '#') {
				$wanted[ltrim($line, '\\')] = true;
			}
		}
		if ($wanted === []) {
			throw new CannotRun('--functions: list is empty');
		}
		return $wanted;
	}

	/** @param list<array{0:int,1:int}> $ranges */
	private function touchesChange(array $ranges, \PhpParser\Node\FunctionLike $node): bool
	{
		foreach ($ranges as [$from, $to]) {
			if ($from <= $node->getEndLine() && $to >= $node->getStartLine()) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array{0:string,1:list<array{name:string,node:\PhpParser\Node\FunctionLike}>} file code and its functions
	 * @throws CannotRun
	 */
	private function parseFile(string $rel): array
	{
		$code = (string) file_get_contents($this->o->root . '/' . $rel);
		try {
			$ast = $this->parser->parse($code);
		} catch (\Throwable $e) {
			throw new CannotRun("could not parse {$rel}: " . $e->getMessage());
		}
		// Names as attributes only (`resolvedName`): the nodes and their source positions, which the mutations cut by, stay as written.
		// A pass of its own: the collector does not descend into a function, and in a shared pass the resolver would not either.
		$resolver = new NodeTraverser();
		$resolver->addVisitor(new NameResolver(null, ['replaceNodes' => false]));
		$resolver->traverse($ast ?? []);
		$collector = new FunctionCollector();
		$traverser = new NodeTraverser();
		$traverser->addVisitor($collector);
		$traverser->traverse($ast ?? []);
		return [$code, $collector->functions];
	}

	/**
	 * @param  list<string> $files
	 * @return array<string,list<array<string,mixed>>> function name → mutations (across the entire tree)
	 * @throws CannotRun
	 */
	private function existingMutations(array $files): array
	{
		$existing = [];
		foreach ($files as $rel) {
			[$code, $functions] = $this->parseFile($rel);
			foreach ($functions as $f) {
				foreach ($this->builder->build($f['node'], $code, $f['name']) as $m) {
					$existing[$f['name']][] = $m;
				}
			}
		}
		return $existing;
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/** Collects functions with their fully qualified names. */
final class FunctionCollector extends NodeVisitorAbstract
{
	/** @var list<array{name:string,node:Node\FunctionLike}> */
	public array $functions = [];
	private string $namespace = '';
	/** @var list<string> */
	private array $classStack = [];

	/** @return int|null */
	public function enterNode(Node $node)
	{
		if ($node instanceof Node\Stmt\Namespace_) {
			$this->namespace = $node->name?->toString() ?? '';
		} elseif ($node instanceof Node\Stmt\ClassLike) {
			if ($node->name === null) {
				return NodeTraverser::DONT_TRAVERSE_CHILDREN; // anonymous class
			}
			$this->classStack[] = $node->name->toString();
		} elseif ($node instanceof Node\Stmt\ClassMethod && $node->stmts !== null && $node->stmts !== []) {
			$class = $this->classStack ? end($this->classStack) : '';
			$fq    = ($this->namespace !== '' ? $this->namespace . '\\' : '') . $class;
			$this->functions[] = ['name' => $fq . '::' . $node->name->toString(), 'node' => $node];
			return NodeTraverser::DONT_TRAVERSE_CHILDREN;
		} elseif ($node instanceof Node\Stmt\Function_ && $node->stmts !== []) {
			$fq = ($this->namespace !== '' ? $this->namespace . '\\' : '') . $node->name->toString();
			$this->functions[] = ['name' => $fq, 'node' => $node];
			return NodeTraverser::DONT_TRAVERSE_CHILDREN;
		}
		return null;
	}

	public function leaveNode(Node $node)
	{
		if ($node instanceof Node\Stmt\ClassLike && $node->name !== null) {
			array_pop($this->classStack);
		}
		return null;
	}
}

<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;

/** Collects branches and result fields inside a function body (nested closures included, named functions excluded). */
final class MutationSiteCollector extends NodeVisitorAbstract
{
	/** @var list<Node> */
	public array $nodes = [];
	public bool $hasYield = false;

	public function enterNode(Node $node)
	{
		if ($node instanceof Node\Expr\Yield_ || $node instanceof Node\Expr\YieldFrom) {
			$this->hasYield = true;
		}
		$this->nodes[] = $node;
		return null;
	}
}

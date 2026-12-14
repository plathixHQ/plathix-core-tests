<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

use PhpParser\Node;
use PhpParser\Parser;

/**
 * `--own-instance <Class>=<expression>`: which instance of a class is the product's own, for the `own` mutation. Every other
 * `new <Class>(…)` in the product's code is replaced by the expression; when the tests stay green, the other instance is not
 * needed by the product now (a foreign value passed as an argument next to its own one).
 * Which instance is the product's own is the product's knowledge, so the product names it; the engine keeps no class name.
 */
final class OwnInstance
{
	private function __construct(
		public readonly string $class,
		public readonly string $expression,
		/** the own expression's constructor arguments (normalized) when it is itself `new <Class>(…)`; null for a factory */
		private readonly ?string $ownArgs,
	) {
	}

	/** @throws CannotRun the value is not `<Class>=<expression>` or the expression does not parse */
	public static function parse(string $value, Parser $parser): self
	{
		$eq = strpos($value, '=');
		if ($eq === false) {
			throw new CannotRun('--own-instance: <Class>=<expression> is required');
		}
		$class      = ltrim(trim(substr($value, 0, $eq)), '\\');
		$expression = trim(substr($value, $eq + 1));
		if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $class) !== 1) {
			throw new CannotRun("--own-instance: '{$class}' is not a class name");
		}
		try {
			$ast = $parser->parse("<?php return {$expression};");
		} catch (\Throwable $e) {
			throw new CannotRun("--own-instance: the expression does not parse: {$e->getMessage()}");
		}
		if ($ast === null || count($ast) !== 1 || !$ast[0] instanceof Node\Stmt\Return_ || $ast[0]->expr === null) {
			throw new CannotRun('--own-instance: the value after = must be one expression');
		}
		$expr    = $ast[0]->expr;
		$ownArgs = null;
		if ($expr instanceof Node\Expr\New_ && $expr->class instanceof Node\Name && strcasecmp(ltrim($expr->class->toString(), '\\'), $class) === 0) {
			$ownArgs = self::args($expr, "<?php return {$expression};");
		}
		return new self($class, $expression, $ownArgs);
	}

	/**
	 * Whether this `new` is another instance of the own class, to be replaced: not inside the class itself (its factory builds
	 * the own instance), and not the own instance written in place (the same arguments as the own expression).
	 *
	 * @param string $function the enclosing function's fully qualified name
	 */
	public function replaces(Node\Expr\New_ $new, string $code, string $function): bool
	{
		if (!$new->class instanceof Node\Name) {
			return false;
		}
		$resolved = $new->class->getAttribute('resolvedName');
		$name     = ltrim(($resolved instanceof Node\Name ? $resolved : $new->class)->toString(), '\\');
		if (strcasecmp($name, $this->class) !== 0 || stripos($function, $this->class . '::') === 0) {
			return false;
		}
		return $this->ownArgs === null || self::args($new, $code) !== $this->ownArgs;
	}

	/** The constructor arguments' source without spaces and leading namespace separators. */
	private static function args(Node\Expr\New_ $new, string $code): string
	{
		$parts = [];
		foreach ($new->args as $arg) {
			$parts[] = substr($code, $arg->getStartFilePos(), $arg->getEndFilePos() - $arg->getStartFilePos() + 1);
		}
		return (string) preg_replace(['/\s+/', '/(?<![A-Za-z0-9_])\\\\/'], ['', ''], implode(',', $parts));
	}
}

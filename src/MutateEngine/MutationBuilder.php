<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;

/**
 * Mutations of one function using the nikic/php-parser AST from vendor Free; edits replace [start,end] with text based on source-text positions.
 * Types: body (body → type default value), branch (if/match/switch/?:/??/&&/||/??=/?-> branches), param, field,
 * call (a statement that is a method/static call or `new` → `;`), assign (`$v = …;` and every later statement of the same list
 * that mentions `$v` → `;`), own (`new <Class>(…)` of the product's own-instance class → the product's own instance).
 * call, assign and own are what makes an explicit call with a foreign value visible: it rides next to a needed call, and a
 * body mutant is caught by the needed one.
 */
final class MutationBuilder
{
	/** Every kind of mutation this builder makes: the one list, the closed exclusion list accepts exactly these */
	public const KINDS = ['body', 'branch', 'param', 'field', 'call', 'assign', 'own'];

	/** @var list<string> functions left out by `@mutation-skip`, each with its reason: the skip is shown in the step summary, not silent */
	private array $skipped = [];

	/**
	 * @param list<string>     $skipParams parameters that are not mutated
	 * @param OwnInstance|null $own        the product's own instance (`--own-instance`); without it there is no `own` mutation
	 */
	public function __construct(private array $skipParams, private ?OwnInstance $own = null)
	{
	}

	/** @return list<string> "line N: reason" of every function that `@mutation-skip` left out so far */
	public function skipped(): array
	{
		return array_values(array_unique($this->skipped));
	}

	/**
	 * @param  string $name the function's fully qualified name (`Fqcn::method`): `own` is not built inside the own-instance class
	 * @return list<array{kind:string,line:int,detail:string,start:int,end:int,text:string}>
	 * @throws CannotRun when a function carries `@mutation-skip` without a reason
	 */
	public function build(Node\FunctionLike $fn, string $code, string $name): array
	{
		$doc = $fn->getDocComment();
		if ($doc !== null && str_contains($doc->getText(), '@mutation-skip')) {
			// A skip is never silent: the reason after the tag is required and goes to the step summary. The reason cannot start with `*`:
			// in `/** @mutation-skip */` the `*` of the closing `*/` is not a reason.
			if (!preg_match('/@mutation-skip[ \t]+([^\s*][^\r\n*]*)/', $doc->getText(), $why)) {
				throw new CannotRun('@mutation-skip without a reason (line ' . $fn->getStartLine() . '): write the reason after the tag');
			}
			$this->skipped[] = 'line ' . $fn->getStartLine() . ': ' . trim($why[1]);
			return [];
		}
		$stmts = $fn->getStmts() ?? [];
		$range = self::stmtsRange($stmts);
		if ($range === null) {
			return [];
		}
		$out = [];
		$add = static function (string $kind, int $line, string $detail, int $start, int $end, string $text) use (&$out): void {
			$out[] = ['kind' => $kind, 'line' => $line, 'detail' => $detail, 'start' => $start, 'end' => $end, 'text' => $text];
		};

		$sites     = new MutationSiteCollector();
		$traverser = new NodeTraverser();
		$traverser->addVisitor($sites);
		$traverser->traverse($stmts);

		// body
		if (!$sites->hasYield) {
			$add('body', $fn->getStartLine(), 'body → default value', $range[0], $range[1], self::typeDefault($fn->getReturnType()));
		}

		// param
		foreach ($fn->getParams() as $param) {
			if ($param->variadic || $param->byRef || $param->flags !== 0 || !$param->var instanceof Node\Expr\Variable || !is_string($param->var->name)) {
				continue;
			}
			$name = $param->var->name;
			if (in_array($name, $this->skipParams, true)) {
				continue;
			}
			$default = self::paramDefault($param, $code);
			if ($default === null) {
				continue;
			}
			$add('param', $param->getStartLine(), "parameter \${$name} → {$default}", $range[0], $range[0] - 1, "\${$name} = {$default}; ");
		}

		// branch, field, own
		foreach ($sites->nodes as $n) {
			$this->siteMutations($n, $code, $add);
			if ($this->own !== null && $n instanceof Node\Expr\New_ && $this->own->replaces($n, $code, $name)) {
				$add('own', $n->getStartLine(), self::brief($code, $n) . ' → own instance', $n->getStartFilePos(), $n->getEndFilePos(), '(' . $this->own->expression . ')');
			}
		}

		// call, assign: in the body and in every nested statement list
		foreach (self::statementLists($stmts, $sites->nodes) as $list) {
			self::listMutations($list, $code, $add);
		}
		return $out;
	}

	/**
	 * @param list<Node\Stmt>                            $list one statement list
	 * @param callable(string,int,string,int,int,string):void $add
	 */
	private static function listMutations(array $list, string $code, callable $add): void
	{
		foreach ($list as $i => $stmt) {
			if (!$stmt instanceof Node\Stmt\Expression) {
				continue;
			}
			$e = $stmt->expr;
			if ($e instanceof Node\Expr\MethodCall || $e instanceof Node\Expr\NullsafeMethodCall || $e instanceof Node\Expr\StaticCall || $e instanceof Node\Expr\New_) {
				// `;` and not '': a braceless body (`if ($x) foo();`) would otherwise take the next statement.
				$add('call', $stmt->getStartLine(), 'call removed: ' . self::brief($code, $e), $stmt->getStartFilePos(), $stmt->getEndFilePos(), ';');
			} elseif ($e instanceof Node\Expr\Assign && $e->var instanceof Node\Expr\Variable && is_string($e->var->name) && $e->var->name !== 'this') {
				// The assignment goes with every later statement that mentions the variable: removed alone, the first use would fail
				// on an undefined variable and the mutant would be caught by the error, not by a test of what the line is for.
				$var     = $e->var->name;
				$removed = [$stmt];
				foreach (array_slice($list, $i + 1) as $next) {
					if (self::mentions($next, $var)) {
						$removed[] = $next;
					}
				}
				$start = $stmt->getStartFilePos();
				$end   = $removed[count($removed) - 1]->getEndFilePos();
				$text  = '';
				$at    = $start;
				foreach ($removed as $r) {
					$text .= substr($code, $at, $r->getStartFilePos() - $at) . ';';
					$at    = $r->getEndFilePos() + 1;
				}
				$add('assign', $stmt->getStartLine(), "assignment \${$var} removed with " . (count($removed) - 1) . ' use(s)', $start, $end, $text);
			}
		}
	}

	/**
	 * The body and every statement list nested in it (branches, loops, try/catch/finally, cases, closures).
	 *
	 * @param  array<Node\Stmt> $stmts the body
	 * @param  list<Node>      $nodes every node of the body
	 * @return list<list<Node\Stmt>>
	 */
	private static function statementLists(array $stmts, array $nodes): array
	{
		$lists = [array_values($stmts)];
		foreach ($nodes as $n) {
			foreach ($n->getSubNodeNames() as $sub) {
				$value = $n->{$sub};
				if (is_array($value) && $value !== [] && array_filter($value, static fn ($v): bool => !$v instanceof Node\Stmt) === []) {
					$lists[] = array_values($value);
				}
			}
		}
		return $lists;
	}

	private static function mentions(Node $node, string $var): bool
	{
		return (new NodeFinder())->findFirst($node, static fn (Node $n): bool => $n instanceof Node\Expr\Variable && $n->name === $var) !== null;
	}

	/** The node's source on one line, cut to 60 characters: the mutation's detail, stable enough for an exclusion record. */
	private static function brief(string $code, Node $node): string
	{
		$text = (string) preg_replace('/\s+/', ' ', self::source($code, $node));
		return strlen($text) > 60 ? substr($text, 0, 57) . '...' : $text;
	}

	/** @param callable(string,int,string,int,int,string):void $add */
	private function siteMutations(Node $n, string $code, callable $add): void
	{
		if ($n instanceof Node\Stmt\If_) {
			$parts = [['then', $n->stmts]];
			foreach ($n->elseifs as $elseif) {
				$parts[] = ['elseif', $elseif->stmts];
			}
			if ($n->else !== null) {
				$parts[] = ['else', $n->else->stmts];
			}
			foreach ($parts as [$label, $body]) {
				$r = self::stmtsRange($body);
				if ($r !== null) {
					$add('branch', $n->getStartLine(), "{$label} branch removed", $r[0], $r[1], self::emptyBranch($code, $r[0]));
				}
			}
		} elseif ($n instanceof Node\Expr\Ternary) {
			if ($n->if === null) {
				$add('branch', $n->getStartLine(), '?: → condition only', $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->cond) . ')');
			} else {
				$add('branch', $n->getStartLine(), '?: → then only', $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->if) . ')');
				$add('branch', $n->getStartLine(), '?: → else only', $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->else) . ')');
			}
		} elseif ($n instanceof Node\Expr\BinaryOp\Coalesce) {
			$add('branch', $n->getStartLine(), '?? → left side only', $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->left) . ')');
			$add('branch', $n->getStartLine(), '?? → right side only', $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->right) . ')');
		} elseif ($n instanceof Node\Expr\Match_) {
			foreach ($n->arms as $i => $arm) {
				$add('branch', $arm->getStartLine(), 'match arm #' . ($i + 1) . ' removed', $arm->getStartFilePos(), self::withTrailingComma($code, $arm->getEndFilePos()), '');
			}
		} elseif ($n instanceof Node\Stmt\Switch_) {
			foreach ($n->cases as $case) {
				$r         = self::stmtsRange($case->stmts);
				$onlyBreak = count($case->stmts) === 1 && $case->stmts[0] instanceof Node\Stmt\Break_;
				if ($r !== null && !$onlyBreak) {
					$label = $case->cond === null ? 'default' : 'case ' . self::source($code, $case->cond);
					$add('branch', $case->getStartLine(), "switch {$label}: body → break", $r[0], $r[1], 'break;');
				}
			}
		} elseif ($n instanceof Node\Expr\BinaryOp\BooleanAnd || $n instanceof Node\Expr\BinaryOp\BooleanOr
			|| $n instanceof Node\Expr\BinaryOp\LogicalAnd || $n instanceof Node\Expr\BinaryOp\LogicalOr) {
			$op = ($n instanceof Node\Expr\BinaryOp\BooleanAnd || $n instanceof Node\Expr\BinaryOp\LogicalAnd) ? '&&' : '||';
			$add('branch', $n->getStartLine(), "{$op} → left side only", $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->left) . ')');
			$add('branch', $n->getStartLine(), "{$op} → right side only", $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->right) . ')');
		} elseif ($n instanceof Node\Expr\AssignOp\Coalesce) {
			$add('branch', $n->getStartLine(), '??= → unconditional assignment', $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->var) . ' = ' . self::source($code, $n->expr) . ')');
		} elseif ($n instanceof Node\Expr\NullsafeMethodCall || $n instanceof Node\Expr\NullsafePropertyFetch) {
			$pos = strpos($code, '?->', $n->var->getEndFilePos() + 1);
			if ($pos !== false && $pos <= $n->getEndFilePos()) {
				$add('branch', $n->getStartLine(), '?-> → ->', $pos, $pos + 2, '->');
			}
		} elseif ($n instanceof Node\Stmt\Return_ && $n->expr instanceof Node\Expr\Array_) {
			foreach (self::arrayItems($n->expr, 2) as $item) {
				$what = $item->key instanceof Node\Scalar\String_ ? "field '" . $item->key->value . "'" : 'list element';
				$add('field', $item->getStartLine(), "{$what} removed", $item->getStartFilePos(), self::withTrailingComma($code, $item->getEndFilePos()), '');
			}
		}
	}

	private static function source(string $code, Node $node): string
	{
		return substr($code, $node->getStartFilePos(), $node->getEndFilePos() - $node->getStartFilePos() + 1);
	}

	/**
	 * Body range: from the beginning of the first statement to the end of the last.
	 *
	 * @param  array<Node\Stmt> $stmts
	 * @return array{0:int,1:int}|null
	 */
	private static function stmtsRange(array $stmts): ?array
	{
		if ($stmts === []) {
			return null;
		}
		$first = $stmts[0];
		$last  = $stmts[count($stmts) - 1];
		return [$first->getStartFilePos(), $last->getEndFilePos()];
	}

	/** End of the element including the trailing comma (if present). */
	private static function withTrailingComma(string $code, int $end): int
	{
		$i   = $end + 1;
		$len = strlen($code);
		while ($i < $len && ctype_space($code[$i])) {
			$i++;
		}
		return ($i < $len && $code[$i] === ',') ? $i : $end;
	}

	/** @return list<Node\Expr\ArrayItem> array elements and nested literals up to $depth (without unpacking `...`) */
	private static function arrayItems(Node\Expr\Array_ $array, int $depth): array
	{
		$out = [];
		foreach ($array->items as $item) {
			// php-parser v4 from vendor Free allows null in the element list (`[, $x]`); v5 is analyzed, where null is not allowed.
			// @phpstan-ignore instanceof.alwaysTrue
			if (!$item instanceof Node\Expr\ArrayItem || $item->unpack) {
				continue;
			}
			$out[] = $item;
			if ($depth > 1 && $item->value instanceof Node\Expr\Array_) {
				array_push($out, ...self::arrayItems($item->value, $depth - 1));
			}
		}
		return $out;
	}

	/** Replace a branch body: without braces, the empty space would consume the next statement, so use `{}`. */
	private static function emptyBranch(string $code, int $start): string
	{
		$i = $start - 1;
		while ($i >= 0 && ctype_space($code[$i])) {
			$i--;
		}
		return ($i >= 0 && in_array($code[$i], ['{', ':'], true)) ? '' : '{}';
	}

	private static function typeDefault(?Node $type): string
	{
		if ($type === null) {
			return 'return null;';
		}
		if ($type instanceof Node\NullableType || $type instanceof Node\UnionType) {
			$names = $type instanceof Node\NullableType ? ['null'] : array_map(
				static fn ($t): string => $t instanceof Node\Identifier ? strtolower($t->name) : 'class',
				$type->types
			);
			return in_array('null', $names, true) ? 'return null;' : "throw new \\LogicException('mutant');";
		}
		if ($type instanceof Node\Identifier) {
			return match (strtolower($type->name)) {
				'void' => 'return;',
				'mixed', 'null' => 'return null;',
				'int' => 'return 0;',
				'float' => 'return 0.0;',
				'string' => "return '';",
				'bool', 'false' => 'return false;',
				'true' => 'return true;',
				'array', 'iterable' => 'return [];',
				default => "throw new \\LogicException('mutant');",
			};
		}
		return "throw new \\LogicException('mutant');";
	}

	private static function paramDefault(Node\Param $param, string $code): ?string
	{
		if ($param->default !== null) {
			return self::source($code, $param->default);
		}
		$type = $param->type;
		if ($type === null) {
			return 'null';
		}
		if ($type instanceof Node\NullableType) {
			return 'null';
		}
		if ($type instanceof Node\Identifier) {
			return match (strtolower($type->name)) {
				'int' => '0', 'float' => '0.0', 'string' => "''", 'bool' => 'false',
				'array', 'iterable' => '[]', 'mixed' => 'null',
				default => null,
			};
		}
		return null;
	}
}

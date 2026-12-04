<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

use PhpParser\Node;
use PhpParser\NodeTraverser;

/**
 * Мутации одной функции по AST nikic/php-parser из vendor Free; правка — «заменить [start,end] на text» по позициям исходного текста.
 * Виды: body (тело → значение по умолчанию типа), branch (ветки if/match/switch/?:/??/&&/||/??=/?->), param, field.
 */
final class MutationBuilder
{
	/** @param list<string> $skipParams параметры, которые не мутируются */
	public function __construct(private array $skipParams)
	{
	}

	/**
	 * @return list<array{kind:string,line:int,detail:string,start:int,end:int,text:string}>
	 */
	public function build(Node\FunctionLike $fn, string $code): array
	{
		$doc = $fn->getDocComment();
		if ($doc !== null && str_contains($doc->getText(), '@mutation-skip')) {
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
			$add('body', $fn->getStartLine(), 'тело → значение по умолчанию', $range[0], $range[1], self::typeDefault($fn->getReturnType()));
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
			$add('param', $param->getStartLine(), "параметр \${$name} → {$default}", $range[0], $range[0] - 1, "\${$name} = {$default}; ");
		}

		// branch, field
		foreach ($sites->nodes as $n) {
			$this->siteMutations($n, $code, $add);
		}
		return $out;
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
					$add('branch', $n->getStartLine(), "ветка {$label} удалена", $r[0], $r[1], self::emptyBranch($code, $r[0]));
				}
			}
		} elseif ($n instanceof Node\Expr\Ternary) {
			if ($n->if === null) {
				$add('branch', $n->getStartLine(), '?: → только условие', $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->cond) . ')');
			} else {
				$add('branch', $n->getStartLine(), '?: → только then', $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->if) . ')');
				$add('branch', $n->getStartLine(), '?: → только else', $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->else) . ')');
			}
		} elseif ($n instanceof Node\Expr\BinaryOp\Coalesce) {
			$add('branch', $n->getStartLine(), '?? → только левая часть', $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->left) . ')');
			$add('branch', $n->getStartLine(), '?? → только правая часть', $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->right) . ')');
		} elseif ($n instanceof Node\Expr\Match_) {
			foreach ($n->arms as $i => $arm) {
				$add('branch', $arm->getStartLine(), 'рука match #' . ($i + 1) . ' удалена', $arm->getStartFilePos(), self::withTrailingComma($code, $arm->getEndFilePos()), '');
			}
		} elseif ($n instanceof Node\Stmt\Switch_) {
			foreach ($n->cases as $case) {
				$r         = self::stmtsRange($case->stmts);
				$onlyBreak = count($case->stmts) === 1 && $case->stmts[0] instanceof Node\Stmt\Break_;
				if ($r !== null && !$onlyBreak) {
					$label = $case->cond === null ? 'default' : 'case ' . self::source($code, $case->cond);
					$add('branch', $case->getStartLine(), "switch {$label}: тело → break", $r[0], $r[1], 'break;');
				}
			}
		} elseif ($n instanceof Node\Expr\BinaryOp\BooleanAnd || $n instanceof Node\Expr\BinaryOp\BooleanOr
			|| $n instanceof Node\Expr\BinaryOp\LogicalAnd || $n instanceof Node\Expr\BinaryOp\LogicalOr) {
			$op = ($n instanceof Node\Expr\BinaryOp\BooleanAnd || $n instanceof Node\Expr\BinaryOp\LogicalAnd) ? '&&' : '||';
			$add('branch', $n->getStartLine(), "{$op} → только левая часть", $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->left) . ')');
			$add('branch', $n->getStartLine(), "{$op} → только правая часть", $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->right) . ')');
		} elseif ($n instanceof Node\Expr\AssignOp\Coalesce) {
			$add('branch', $n->getStartLine(), '??= → безусловное присваивание', $n->getStartFilePos(), $n->getEndFilePos(), '(' . self::source($code, $n->var) . ' = ' . self::source($code, $n->expr) . ')');
		} elseif ($n instanceof Node\Expr\NullsafeMethodCall || $n instanceof Node\Expr\NullsafePropertyFetch) {
			$pos = strpos($code, '?->', $n->var->getEndFilePos() + 1);
			if ($pos !== false && $pos <= $n->getEndFilePos()) {
				$add('branch', $n->getStartLine(), '?-> → ->', $pos, $pos + 2, '->');
			}
		} elseif ($n instanceof Node\Stmt\Return_ && $n->expr instanceof Node\Expr\Array_) {
			foreach (self::arrayItems($n->expr, 2) as $item) {
				$what = $item->key instanceof Node\Scalar\String_ ? "поле '" . $item->key->value . "'" : 'элемент списка';
				$add('field', $item->getStartLine(), "{$what} удалён", $item->getStartFilePos(), self::withTrailingComma($code, $item->getEndFilePos()), '');
			}
		}
	}

	private static function source(string $code, Node $node): string
	{
		return substr($code, $node->getStartFilePos(), $node->getEndFilePos() - $node->getStartFilePos() + 1);
	}

	/**
	 * Диапазон тела: от начала первого оператора до конца последнего.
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

	/** Конец элемента вместе с хвостовой запятой (если есть). */
	private static function withTrailingComma(string $code, int $end): int
	{
		$i   = $end + 1;
		$len = strlen($code);
		while ($i < $len && ctype_space($code[$i])) {
			$i++;
		}
		return ($i < $len && $code[$i] === ',') ? $i : $end;
	}

	/** @return list<Node\Expr\ArrayItem> элементы массива и вложенных литералов до глубины $depth (без распаковки `...`) */
	private static function arrayItems(Node\Expr\Array_ $array, int $depth): array
	{
		$out = [];
		foreach ($array->items as $item) {
			// php-parser v4 из vendor Free допускает null в списке элементов (`[, $x]`); анализируется v5, где null нет.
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

	/** Замена тела ветки: без фигурных скобок пустое место съело бы следующий оператор — ставим `{}`. */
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

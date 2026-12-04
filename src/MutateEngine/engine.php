<?php
/**
 * mutate-engine — Т10 sybered/plathix#1616: приёмка «строка нужна Free сейчас»
 * (standards/free-pro-boundary-standard.md §1).
 *
 * Для каждой функции движка Free в КОПИИ дерева применяет по одной мутации и гоняет тесты Free.
 * Мутация, после которой все тесты зелёные, — SURVIVED: строку/ветку/параметр/поле никто во Free не замечает.
 *
 * Мутации (по AST nikic/php-parser из vendor Free, правка — по позициям в исходном тексте):
 *   body    тело функции → return <значение по умолчанию типа> / throw;
 *   branch  каждая ветка if / elseif / else, каждая рука match, каждая сторона ?: и ?? → удалена;
 *   param   каждый параметр → значение по умолчанию (присваивание в начале тела);
 *   field   каждое поле `return ['k' => …]` → удалено.
 * Пометки: `@mutation-skip` в докблоке функции — функция не мутируется; параметры из --skip-params
 * (по умолчанию `taxonomy`, Т11: таксономия в движке) не мутируются.
 *
 * Использование:
 *   mutate-engine <free-root> --scope changed|pro-called|all
 *       [--functions <file>] [--out <tsv>] [--base <ref>] [--paths <a,b,…>] [--skip-params <a,b>]
 *       [--exclusions <json>] [--mode block|report] [--json <file>]
 *       [--select none|deps] [--select-depth <n>] [--skip-baseline]
 *       [--skip-tests <regex-фрагмент>] [--test-cmd <cmd>] [--timeout <sec>] [--max-mutants <n>] [--list] [--keep-copy]
 * --select deps: мутант сначала гоняется только на тестах, ссылающихся на класс мутации и на классы,
 *   зависящие от него (до --select-depth уровней); красный → CAUGHT; зелёный → SURVIVED подтверждается полным прогоном
 *   (выбор не может породить ложный SURVIVED, только ускоряет пойманные). Выбор >60% тестов или пустой — полный прогон.
 * --mode report: выжившие не краснят шаг (код 0), но помечаются «ОТЧЁТ» в итоговой строке и сводке; block (по умолчанию) — код 1.
 * --json: машинная сводка (счётчики, минуты, строки). GITHUB_STEP_SUMMARY (если задан) получает markdown-сводку.
 * --exclusions: закрытый список исключений — JSON-массив записей {function, line, mutation, detail?, reason, approved_by};
 *   исключённая мутация не гоняется и считается отдельным счётчиком (в итоговой строке, сводке, TSV и JSON — не молча);
 *   запись, не совпавшая ни с одной мутацией существующей функции (устарела), даёт код 2.
 * --skip-baseline: не гонять тесты без мутаций (admission Free уже прогнал их на этом кандидате); красная база тогда
 *   проявится как CAUGHT всех мутантов — используйте только там, где зелёная база гарантирована.
 * Коды: 0 — все мутации пойманы (или мутировать нечего); 1 — есть SURVIVED; 2 — не может работать.
 * Исходное дерево не меняется ни при каком выходе: все правки — в копии, копия удаляется.
 */

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

const EXIT_OK = 0;
const EXIT_SURVIVED = 1;
const EXIT_CANNOT = 2;

/** Одна итоговая строка для журнала admission: код и причина. */
function result_line(int $code, string $reason): void
{
	echo "mutate-engine: РЕЗУЛЬТАТ rc={$code} причина: {$reason}\n";
}

/** Сводка в GITHUB_STEP_SUMMARY (если переменная задана) — markdown-абзац. */
function step_summary(string $markdown): void
{
	$file = getenv('GITHUB_STEP_SUMMARY');
	if (is_string($file) && $file !== '') {
		@file_put_contents($file, $markdown . "\n", FILE_APPEND);
	}
}

function cannot(string $message): never
{
	fwrite(STDERR, "mutate-engine: {$message}\n");
	$reason = trim((string) preg_replace('/\s+/', ' ', strtok($message, "\n")));
	result_line(EXIT_CANNOT, $reason);
	step_summary("### Т10 мутационная приёмка: НЕ СМОГ (rc=2)\n\n{$reason}");
	exit(EXIT_CANNOT);
}

// --- аргументы ------------------------------------------------------------------------------
$argv = $_SERVER['argv'];
array_shift($argv);
$root = null;
$opt = [
	'scope' => null, 'functions' => null, 'out' => null, 'base' => 'origin/main',
	'paths' => 'src/Core,src/Infrastructure,src/User,src/Contracts,src/PublicApi,src/Helpers,src/Svg,src/Loader.php',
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
				cannot("--{$name} без значения");
			}
			$opt[$name] = $value;
		} else {
			cannot("неизвестный параметр {$arg}");
		}
	} elseif ($root === null) {
		$root = $arg;
	} else {
		cannot("лишний аргумент {$arg}");
	}
}
if ($root === null || !is_dir($root)) {
	cannot('нужен <free-root> — существующий каталог');
}
$root = rtrim((string) realpath($root), '/');
if (!in_array($opt['mode'], ['block', 'report'], true)) {
	cannot('--mode: block | report');
}
if (!in_array($opt['scope'], ['changed', 'pro-called', 'all'], true)) {
	cannot('--scope обязателен: changed | pro-called | all');
}
if ($opt['scope'] === 'pro-called' && $opt['functions'] === null) {
	cannot('--scope pro-called требует --functions <file> (список строит PRO-сторона)');
}
if (!is_file($root . '/vendor/autoload.php')) {
	cannot("нет {$root}/vendor/autoload.php (php-parser) — не plugin-контекст Free");
}
require $root . '/vendor/autoload.php';
if (!class_exists(ParserFactory::class)) {
	cannot('нет nikic/php-parser в vendor Free');
}
$testCmd = $opt['test-cmd'] ?? 'php vendor/bin/phpunit';
if ($opt['test-cmd'] === null && !is_file($root . '/vendor/bin/phpunit')) {
	cannot('нет vendor/bin/phpunit в корне Free');
}
foreach (['rsync', 'timeout'] as $bin) {
	if (trim((string) shell_exec('command -v ' . $bin)) === '') {
		cannot("нет {$bin} (NO_DEP)");
	}
}
if ($opt['skip-tests'] !== null) {
	// Тесты, красные в копии без мутаций по причине, не связанной с движком (порядок обхода каталога и т. п.).
	$testCmd .= ' --filter ' . escapeshellarg('/^(?!.*(?:' . $opt['skip-tests'] . ')).*$/');
}
$skipParams = array_filter(array_map('trim', explode(',', $opt['skip-params'])));

// --- список функций из --functions ----------------------------------------------------------
$wanted = null; // ['Fqcn::method' => true] — нормализовано без ведущего слэша
if ($opt['functions'] !== null) {
	if (!is_file($opt['functions'])) {
		cannot("--functions: нет файла {$opt['functions']}");
	}
	$wanted = [];
	foreach (file($opt['functions'], FILE_IGNORE_NEW_LINES) as $line) {
		$line = trim($line);
		if ($line !== '' && $line[0] !== '#') {
			$wanted[ltrim($line, '\\')] = true;
		}
	}
	if ($wanted === []) {
		cannot('--functions: список пуст');
	}
}

// --- файлы и диапазоны scope ----------------------------------------------------------------
/** @return list<string> относительные пути .php движка */
function engine_files(string $root, string $paths): array
{
	$files = [];
	foreach (explode(',', $paths) as $rel) {
		$rel = trim($rel);
		$abs = $root . '/' . $rel;
		if (is_file($abs)) {
			$files[] = $rel;
		} elseif (is_dir($abs)) {
			$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($abs, FilesystemIterator::SKIP_DOTS));
			foreach ($it as $file) {
				if ($file->isFile() && $file->getExtension() === 'php') {
					$files[] = ltrim(substr($file->getPathname(), strlen($root)), '/');
				}
			}
		}
	}
	sort($files);
	return $files;
}

$files = engine_files($root, $opt['paths']);
$allFiles = $files;
$changedRanges = null; // [file => list<[from,to]>]
if ($opt['scope'] === 'changed') {
	$cmd = 'git -C ' . escapeshellarg($root) . ' merge-base ' . escapeshellarg($opt['base']) . ' HEAD 2>&1';
	$base = trim((string) shell_exec($cmd));
	if (!preg_match('/^[0-9a-f]{40}$/', $base)) {
		cannot("--scope changed: нет базы {$opt['base']} (git merge-base): {$base}");
	}
	$diff = shell_exec('git -C ' . escapeshellarg($root) . ' diff -U0 --no-color ' . escapeshellarg($base) . ' -- ' . implode(' ', array_map('escapeshellarg', array_map('trim', explode(',', $opt['paths'])))) . ' 2>&1');
	if ($diff === null) {
		cannot('git diff не выполнился');
	}
	$changedRanges = [];
	$current = null;
	foreach (explode("\n", $diff) as $line) {
		if (str_starts_with($line, '+++ b/')) {
			$current = substr($line, 6);
		} elseif ($current !== null && preg_match('/^@@ -\S+ \+(\d+)(?:,(\d+))? @@/', $line, $m)) {
			$count = ($m[2] ?? '') === '' ? 1 : (int) $m[2];
			$from = (int) $m[1];
			$changedRanges[$current][] = [$from, $from + max($count, 1) - 1];
		}
	}
	$files = array_values(array_filter($files, static fn (string $f): bool => isset($changedRanges[$f])));
}

// --- разбор функций и построение мутаций ----------------------------------------------------
$parser = (new ParserFactory())->createForNewestSupportedVersion();

/** Собирает функции с их полным именем. */
final class FunctionCollector extends NodeVisitorAbstract
{
	/** @var list<array{name:string,node:Node\FunctionLike}> */
	public array $functions = [];
	private string $namespace = '';
	/** @var list<string> */
	private array $classStack = [];

	public function enterNode(Node $node)
	{
		if ($node instanceof Node\Stmt\Namespace_) {
			$this->namespace = $node->name?->toString() ?? '';
		} elseif ($node instanceof Node\Stmt\ClassLike) {
			if ($node->name === null) {
				return NodeTraverser::DONT_TRAVERSE_CHILDREN; // анонимный класс
			}
			$this->classStack[] = $node->name->toString();
		} elseif ($node instanceof Node\Stmt\ClassMethod && $node->stmts !== null && $node->stmts !== []) {
			$class = $this->classStack ? end($this->classStack) : '';
			$fq = ($this->namespace !== '' ? $this->namespace . '\\' : '') . $class;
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

/** Собирает ветки, поля результата внутри тела функции (вложенные замыкания входят, именованные функции — нет). */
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

function src(string $code, Node $node): string
{
	return substr($code, $node->getStartFilePos(), $node->getEndFilePos() - $node->getStartFilePos() + 1);
}

/** Диапазон тела: от начала первого оператора до конца последнего. */
function stmts_range(array $stmts): ?array
{
	if ($stmts === []) {
		return null;
	}
	$first = $stmts[0];
	$last = $stmts[count($stmts) - 1];
	return [$first->getStartFilePos(), $last->getEndFilePos()];
}

/** Конец элемента вместе с хвостовой запятой (если есть). */
function with_trailing_comma(string $code, int $end): int
{
	$i = $end + 1;
	$len = strlen($code);
	while ($i < $len && ctype_space($code[$i])) {
		$i++;
	}
	return ($i < $len && $code[$i] === ',') ? $i : $end;
}

/** @return list<Node\Expr\ArrayItem> элементы массива и вложенных литералов до глубины $depth (без распаковки `...`) */
function array_array_items(Node\Expr\Array_ $array, int $depth): array
{
	$out = [];
	foreach ($array->items as $item) {
		if (!$item instanceof Node\Expr\ArrayItem || $item->unpack) {
			continue;
		}
		$out[] = $item;
		if ($depth > 1 && $item->value instanceof Node\Expr\Array_) {
			array_push($out, ...array_array_items($item->value, $depth - 1));
		}
	}
	return $out;
}

/** Замена тела ветки: без фигурных скобок пустое место съело бы следующий оператор — ставим `{}`. */
function empty_branch(string $code, int $start): string
{
	$i = $start - 1;
	while ($i >= 0 && ctype_space($code[$i])) {
		$i--;
	}
	return ($i >= 0 && in_array($code[$i], ['{', ':'], true)) ? '' : '{}';
}

function type_default(?Node $type): ?string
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

function param_default(Node\Param $param, string $code): ?string
{
	if ($param->default !== null) {
		return src($code, $param->default);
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

/**
 * @return list<array{kind:string,line:int,detail:string,start:int,end:int,text:string}> правки «заменить [start,end] на text»
 */
function build_mutations(Node\FunctionLike $fn, string $code, array $skipParams): array
{
	$doc = $fn->getDocComment();
	if ($doc !== null && str_contains($doc->getText(), '@mutation-skip')) {
		return [];
	}
	$stmts = $fn->getStmts() ?? [];
	$range = stmts_range($stmts);
	if ($range === null) {
		return [];
	}
	$out = [];
	$add = static function (string $kind, int $line, string $detail, int $start, int $end, string $text) use (&$out): void {
		$out[] = ['kind' => $kind, 'line' => $line, 'detail' => $detail, 'start' => $start, 'end' => $end, 'text' => $text];
	};

	$sites = new MutationSiteCollector();
	$traverser = new NodeTraverser();
	$traverser->addVisitor($sites);
	$traverser->traverse($stmts);

	// body
	if (!$sites->hasYield) {
		$add('body', $fn->getStartLine(), 'тело → значение по умолчанию', $range[0], $range[1], type_default($fn->getReturnType()));
	}

	// param
	foreach ($fn->getParams() as $param) {
		if ($param->variadic || $param->byRef || $param->flags !== 0 || !$param->var instanceof Node\Expr\Variable || !is_string($param->var->name)) {
			continue;
		}
		$name = $param->var->name;
		if (in_array($name, $skipParams, true)) {
			continue;
		}
		$default = param_default($param, $code);
		if ($default === null) {
			continue;
		}
		$add('param', $param->getStartLine(), "параметр \${$name} → {$default}", $range[0], $range[0] - 1, "\${$name} = {$default}; ");
	}

	// branch, field
	foreach ($sites->nodes as $n) {
		if ($n instanceof Node\Stmt\If_) {
			$parts = [['then', $n->stmts]];
			foreach ($n->elseifs as $elseif) {
				$parts[] = ['elseif', $elseif->stmts];
			}
			if ($n->else !== null) {
				$parts[] = ['else', $n->else->stmts];
			}
			foreach ($parts as [$label, $body]) {
				$r = stmts_range($body);
				if ($r !== null) {
					$add('branch', $n->getStartLine(), "ветка {$label} удалена", $r[0], $r[1], empty_branch($code, $r[0]));
				}
			}
		} elseif ($n instanceof Node\Expr\Ternary) {
			if ($n->if === null) {
				$add('branch', $n->getStartLine(), '?: → только условие', $n->getStartFilePos(), $n->getEndFilePos(), '(' . src($code, $n->cond) . ')');
			} else {
				$add('branch', $n->getStartLine(), '?: → только then', $n->getStartFilePos(), $n->getEndFilePos(), '(' . src($code, $n->if) . ')');
				$add('branch', $n->getStartLine(), '?: → только else', $n->getStartFilePos(), $n->getEndFilePos(), '(' . src($code, $n->else) . ')');
			}
		} elseif ($n instanceof Node\Expr\BinaryOp\Coalesce) {
			$add('branch', $n->getStartLine(), '?? → только левая часть', $n->getStartFilePos(), $n->getEndFilePos(), '(' . src($code, $n->left) . ')');
			$add('branch', $n->getStartLine(), '?? → только правая часть', $n->getStartFilePos(), $n->getEndFilePos(), '(' . src($code, $n->right) . ')');
		} elseif ($n instanceof Node\Expr\Match_) {
			foreach ($n->arms as $i => $arm) {
				$add('branch', $arm->getStartLine(), 'рука match #' . ($i + 1) . ' удалена', $arm->getStartFilePos(), with_trailing_comma($code, $arm->getEndFilePos()), '');
			}
		} elseif ($n instanceof Node\Stmt\Switch_) {
			foreach ($n->cases as $case) {
				$r = stmts_range($case->stmts);
				$onlyBreak = count($case->stmts) === 1 && $case->stmts[0] instanceof Node\Stmt\Break_;
				if ($r !== null && !$onlyBreak) {
					$label = $case->cond === null ? 'default' : 'case ' . src($code, $case->cond);
					$add('branch', $case->getStartLine(), "switch {$label}: тело → break", $r[0], $r[1], 'break;');
				}
			}
		} elseif ($n instanceof Node\Expr\BinaryOp\BooleanAnd || $n instanceof Node\Expr\BinaryOp\BooleanOr
			|| $n instanceof Node\Expr\BinaryOp\LogicalAnd || $n instanceof Node\Expr\BinaryOp\LogicalOr) {
			$op = ($n instanceof Node\Expr\BinaryOp\BooleanAnd || $n instanceof Node\Expr\BinaryOp\LogicalAnd) ? '&&' : '||';
			$add('branch', $n->getStartLine(), "{$op} → только левая часть", $n->getStartFilePos(), $n->getEndFilePos(), '(' . src($code, $n->left) . ')');
			$add('branch', $n->getStartLine(), "{$op} → только правая часть", $n->getStartFilePos(), $n->getEndFilePos(), '(' . src($code, $n->right) . ')');
		} elseif ($n instanceof Node\Expr\AssignOp\Coalesce) {
			$add('branch', $n->getStartLine(), '??= → безусловное присваивание', $n->getStartFilePos(), $n->getEndFilePos(), '(' . src($code, $n->var) . ' = ' . src($code, $n->expr) . ')');
		} elseif ($n instanceof Node\Expr\NullsafeMethodCall || $n instanceof Node\Expr\NullsafePropertyFetch) {
			$pos = strpos($code, '?->', $n->var->getEndFilePos() + 1);
			if ($pos !== false && $pos <= $n->getEndFilePos()) {
				$add('branch', $n->getStartLine(), '?-> → ->', $pos, $pos + 2, '->');
			}
		} elseif ($n instanceof Node\Stmt\Return_ && $n->expr instanceof Node\Expr\Array_) {
			foreach (array_array_items($n->expr, 2) as $item) {
				$what = $item->key instanceof Node\Scalar\String_ ? "поле '" . $item->key->value . "'" : 'элемент списка';
				$add('field', $item->getStartLine(), "{$what} удалён", $item->getStartFilePos(), with_trailing_comma($code, $item->getEndFilePos()), '');
			}
		}
	}
	return $out;
}

// --- план -----------------------------------------------------------------------------------
$plan = []; // list<array{file,name,kind,line,detail,start,end,text}>
foreach ($files as $rel) {
	$code = (string) file_get_contents($root . '/' . $rel);
	try {
		$ast = $parser->parse($code);
	} catch (Throwable $e) {
		cannot("не разобрать {$rel}: " . $e->getMessage());
	}
	$collector = new FunctionCollector();
	$traverser = new NodeTraverser();
	$traverser->addVisitor($collector);
	$traverser->traverse($ast ?? []);
	foreach ($collector->functions as $f) {
		if ($wanted !== null && !isset($wanted[$f['name']])) {
			continue;
		}
		if ($changedRanges !== null) {
			$hit = false;
			foreach ($changedRanges[$rel] as [$from, $to]) {
				if ($from <= $f['node']->getEndLine() && $to >= $f['node']->getStartLine()) {
					$hit = true;
					break;
				}
			}
			if (!$hit) {
				continue;
			}
		}
		foreach (build_mutations($f['node'], $code, $skipParams) as $m) {
			$plan[] = ['file' => $rel, 'name' => $f['name']] + $m;
		}
	}
}
$excluded = []; // list<array{plan row, reason, approved_by}>
if ($opt['exclusions'] !== null) {
	if (!is_file($opt['exclusions'])) {
		cannot("--exclusions: нет файла {$opt['exclusions']}");
	}
	$entries = json_decode((string) file_get_contents($opt['exclusions']), true);
	if (!is_array($entries) || !array_is_list($entries)) {
		cannot('--exclusions: ожидается JSON-массив записей');
	}
	$kinds = ['body', 'branch', 'param', 'field'];
	$seen = [];
	foreach ($entries as $i => $e) {
		foreach (['function', 'mutation', 'reason', 'approved_by'] as $k) {
			if (!is_array($e) || !isset($e[$k]) || !is_string($e[$k]) || trim($e[$k]) === '') {
				cannot("--exclusions: запись #{$i} без обязательного поля '{$k}' (исключение — только с причиной и тем, кто утвердил)");
			}
		}
		if (!isset($e['line']) || !is_int($e['line']) || !in_array($e['mutation'], $kinds, true)) {
			cannot("--exclusions: запись #{$i}: нужны целое 'line' и 'mutation' из " . implode('|', $kinds));
		}
		$key = $e['function'] . '|' . $e['line'] . '|' . $e['mutation'] . '|' . ($e['detail'] ?? '');
		if (isset($seen[$key])) {
			cannot("--exclusions: запись #{$i} повторяет предыдущую ({$key})");
		}
		$seen[$key] = true;
	}
	// Устаревшие записи: каждая обязана совпасть хотя бы с одной мутацией существующей функции — по всему дереву, не только по scope.
	$existing = []; // name => list<mutation>
	foreach ($allFiles as $rel) {
		$code = (string) file_get_contents($root . '/' . $rel);
		try {
			$ast = $parser->parse($code);
		} catch (Throwable $ex) {
			cannot("не разобрать {$rel}: " . $ex->getMessage());
		}
		$collector = new FunctionCollector();
		$tr = new NodeTraverser();
		$tr->addVisitor($collector);
		$tr->traverse($ast ?? []);
		foreach ($collector->functions as $f) {
			foreach (build_mutations($f['node'], $code, $skipParams) as $m) {
				$existing[$f['name']][] = $m;
			}
		}
	}
	$matches = static function (array $e, array $m): bool {
		return $m['kind'] === $e['mutation'] && $m['line'] === $e['line'] && (!isset($e['detail']) || str_contains($m['detail'], $e['detail']));
	};
	foreach ($entries as $i => $e) {
		$hits = 0;
		foreach ($existing[ltrim($e['function'], '\\')] ?? [] as $m) {
			if ($matches($e, $m)) {
				$hits++;
			}
		}
		if ($hits > 1) {
			cannot("--exclusions: запись #{$i} неоднозначна — под неё подходят {$hits} мутаций ({$e['function']}, строка {$e['line']}, {$e['mutation']}): уточните 'detail', исключение должно указывать ровно одну мутацию");
		}
		if ($hits === 0) {
			cannot("--exclusions: запись #{$i} устарела — нет мутации {$e['mutation']} в {$e['function']} на строке {$e['line']}" . (isset($e['detail']) ? " ({$e['detail']})" : '') . ': пересмотрите список');
		}
	}
	$kept = [];
	foreach ($plan as $row) {
		$ex = null;
		foreach ($entries as $e) {
			if (ltrim($e['function'], '\\') === $row['name'] && $matches($e, $row)) {
				$ex = $e;
				break;
			}
		}
		if ($ex === null) {
			$kept[] = $row;
		} else {
			$excluded[] = ['row' => $row, 'reason' => $ex['reason'], 'approved_by' => $ex['approved_by']];
		}
	}
	$plan = $kept;
}
if ($opt['max-mutants'] !== null) {
	$plan = array_slice($plan, 0, (int) $opt['max-mutants']);
}
if ($wanted !== null && $plan === []) {
	fwrite(STDERR, "mutate-engine: ни одна функция из --functions не найдена в scope — список или пути неверны\n");
	exit(EXIT_CANNOT);
}

$tsvHead = "file\tfunction\tmutation\tline\tdetail\tresult\tred_test\n";
$tsv = $opt['out'] !== null ? fopen($opt['out'], 'w') : null;
if ($opt['out'] !== null && $tsv === false) {
	cannot("не открыть --out {$opt['out']}");
}
if ($tsv) {
	fwrite($tsv, $tsvHead);
}
if ($plan === []) {
	echo "mutate-engine: в scope '{$opt['scope']}' нет функций движка для мутации — проверять нечего\n";
	result_line(EXIT_OK, 'нет функций движка в scope — проверять нечего');
	step_summary("### Т10 мутационная приёмка: нечего проверять\n\nВ scope `{$opt['scope']}` нет функций движка.");
	exit(EXIT_OK);
}
if ($flags['list']) {
	foreach ($plan as $p) {
		printf("%s\t%s\t%s\t%d\t%s\n", $p['file'], $p['name'], $p['kind'], $p['line'], $p['detail']);
	}
	printf("mutants: %d\n", count($plan));
	exit(EXIT_OK);
}


// --- выбор тестов по зависимостям классов ------------------------------------------------------
/** @return array<string,true> короткие имена классов/функций, встречающиеся в PHP-файле (лексемы) */
function referenced_names(string $file): array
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

/** @return list<string> короткие имена типов, объявленных в файле */
function declared_types(string $file): array
{
	$out = [];
	$tokens = token_get_all((string) file_get_contents($file));
	$count = count($tokens);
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

/** Индекс: зависимые классы src и ссылки тестов. */
function build_selection_index(string $copy): array
{
	$dependents = []; // short name => [short names of types that reference it]
	foreach (engine_files($copy, 'src') as $rel) {
		$types = declared_types($copy . '/' . $rel);
		if ($types === []) {
			continue;
		}
		foreach (referenced_names($copy . '/' . $rel) as $name => $_) {
			foreach ($types as $type) {
				if ($type !== $name) {
					$dependents[$name][$type] = true;
				}
			}
		}
	}
	$tests = []; // rel path => names
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($copy . '/tests', FilesystemIterator::SKIP_DOTS));
	foreach ($it as $file) {
		if ($file->isFile() && $file->getExtension() === 'php' && str_ends_with($file->getFilename(), 'Test.php') && !str_contains($file->getPathname(), '/e2e/')) {
			$tests[ltrim(substr($file->getPathname(), strlen($copy)), '/')] = referenced_names($file->getPathname());
		}
	}
	return [$dependents, $tests];
}

/** @return list<string>|null тест-файлы для мутации класса или null — полный прогон */
function select_tests(string $class, array $dependents, array $tests, int $depth): ?array
{
	$closure = [$class => true];
	$frontier = [$class];
	for ($d = 0; $d < $depth; $d++) {
		$next = [];
		foreach ($frontier as $c) {
			foreach (array_keys($dependents[$c] ?? []) as $dep) {
				if (!isset($closure[$dep])) {
					$closure[$dep] = true;
					$next[] = $dep;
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

/** Конфиг phpunit с выбранными тест-файлами: [имя файла конфига в копии, исходный xml, выборочный xml] или null. */
function selection_config(string $copy, string $testCmd, array $picked): ?array
{
	$candidates = preg_match('/(?:^|\s)-c\s+(\S+)/', $testCmd, $m) ? [$m[1]] : ['phpunit.xml', 'phpunit.xml.dist'];
	foreach ($candidates as $cfg) {
		if (is_file($copy . '/' . $cfg)) {
			$xml = (string) file_get_contents($copy . '/' . $cfg);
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

// --- копия дерева ---------------------------------------------------------------------------
$work = sys_get_temp_dir() . '/plathix-mutate-' . getmypid() . '-' . bin2hex(random_bytes(3));
$copy = $work . '/tree';
$tmpdir = $work . '/tmp';
if (!mkdir($copy, 0700, true) || !mkdir($tmpdir, 0700)) {
	cannot("не создать {$work}");
}
$keep = $flags['keep-copy'];
$cleanup = static function () use ($work, &$keep): void {
	if (!$keep && is_dir($work)) {
		exec('rm -rf ' . escapeshellarg($work));
	}
};
register_shutdown_function($cleanup);
if (function_exists('pcntl_signal')) {
	pcntl_async_signals(true);
	foreach ([SIGINT, SIGTERM, SIGHUP] as $sig) {
		pcntl_signal($sig, static function () use ($cleanup): void {
			$cleanup();
			exit(EXIT_CANNOT);
		});
	}
}
$excludes = ['.git', 'node_modules', 'builds', 'scratch', 'playwright-report', 'test-results', 'spec', 'docs', '.local-tools'];
$excludeArgs = '';
foreach ($excludes as $e) {
	$excludeArgs .= ' --exclude=' . escapeshellarg('/' . $e);
}
// Место: оценка размера копии (без исключённого и без vendor — он идёт ссылками) до копирования.
$duExclude = '';
foreach ($excludes as $e) {
	$duExclude .= ' --exclude=' . escapeshellarg($e);
}
$estimateKb = (int) trim((string) shell_exec('du -sk' . $duExclude . ' ' . escapeshellarg($root) . ' 2>/dev/null | cut -f1'));
$freeKb = (int) (disk_free_space($work) / 1024);
if ($estimateKb > 0 && $freeKb < (int) ($estimateKb * 1.5) + 204800) {
	cannot(sprintf('мало места в %s: нужно ≥ %.1f ГБ, свободно %.1f ГБ (каталог копии задаётся TMPDIR)', dirname($work), ($estimateKb * 1.5 + 204800) / 1048576, $freeKb / 1048576));
}
$rsync = 'rsync -a' . $excludeArgs . ' --exclude=/vendor '
	. escapeshellarg($root . '/') . ' ' . escapeshellarg($copy . '/') . ' 2>&1';
exec($rsync, $rsyncOut, $rsyncRc);
if ($rsyncRc !== 0) {
	cannot('rsync копии не удался: ' . implode(' ', array_slice($rsyncOut, -3)));
}
// vendor: жёсткие ссылки (одна ФС) либо копия; пути autoload остаются относительно копии. Мутируются только файлы
// src/, перед записью мутанта ссылка разрывается (write_fresh), поэтому оригинал не меняется.
exec('cp -al ' . escapeshellarg($root . '/vendor') . ' ' . escapeshellarg($copy . '/vendor') . ' 2>/dev/null', $o1, $linkRc);
if ($linkRc !== 0) {
	exec('rm -rf ' . escapeshellarg($copy . '/vendor') . ' && cp -a ' . escapeshellarg($root . '/vendor') . ' ' . escapeshellarg($copy . '/vendor') . ' 2>&1', $o2, $cpRc);
	if ($cpRc !== 0) {
		cannot('не скопировать vendor: ' . implode(' ', array_slice($o2, -2)));
	}
}

// node_modules нужны тестам только на чтение (сканеры CSS/JS) — ссылка вместо копии 1,2 ГБ.
if (is_dir($root . '/node_modules')) {
	symlink($root . '/node_modules', $copy . '/node_modules');
}
/** Запись нового файла вместо правки inode: жёсткая ссылка на исходное дерево не должна меняться. */
function write_fresh(string $path, string $content): void
{
	@unlink($path);
	file_put_contents($path, $content);
}

$cacheFile = $work . '/result.cache';
function run_tests(string $copy, string $tmpdir, string $cacheFile, string $testCmd, int $timeout, bool $full): array
{
	$extra = $full ? '' : ' --stop-on-defect';
	$cmd = 'cd ' . escapeshellarg($copy) . ' && TMPDIR=' . escapeshellarg($tmpdir) . ' timeout ' . $timeout . ' ' . $testCmd
		. ' --no-progress --colors=never --order-by=defects --cache-result --cache-result-file=' . escapeshellarg($cacheFile) . $extra . ' 2>&1';
	$output = [];
	exec($cmd, $output, $rc);
	if ($rc !== 0 && $rc !== 124 && preg_match('/Unknown option|cannot be used|Cannot open file|Could not read XML|No tests executed|Option .* requires/i', implode("\n", $output))) {
		fwrite(STDERR, "mutate-engine: запуск тестов сломан (не красный тест, а ошибка инструмента), rc={$rc}:\n" . implode("\n", array_slice($output, -8)) . "\n");
		exit(EXIT_CANNOT);
	}
	return [$rc, $output];
}

// База: тесты в копии обязаны быть зелёными — иначе красный мутант ничего не доказывает.
$baseRc = 0;
$baseOut = [];
if (!$flags['skip-baseline']) {
	[$baseRc, $baseOut] = run_tests($copy, $tmpdir, $cacheFile, $testCmd, 1800, true);
}
if ($baseRc !== 0) {
	fwrite(STDERR, "mutate-engine: тесты в копии без мутаций красные (rc={$baseRc}) — мутации ничего не докажут:\n" . implode("\n", array_slice($baseOut, -15)) . "\n");
	exit(EXIT_CANNOT);
}

// --- прогон мутаций -------------------------------------------------------------------------
$selIndex = $opt['select'] === 'deps' ? build_selection_index($copy) : null;
$selCache = [];
$startedAt = microtime(true);
$rows = [];
foreach ($excluded as $x) {
	$r = [$x['row']['file'], $x['row']['name'], $x['row']['kind'], (string) $x['row']['line'], $x['row']['detail'], 'EXCLUDED', $x['reason'] . ' (утвердил: ' . $x['approved_by'] . ')'];
	$rows[] = $r;
	if ($tsv) {
		fwrite($tsv, implode("\t", $r) . "\n");
	}
}
$survived = 0;
$total = 0;
$invalid = 0;
$timeout = (int) $opt['timeout'];
foreach ($plan as $p) {
	$total++;
	$path = $copy . '/' . $p['file'];
	$original = (string) file_get_contents($root . '/' . $p['file']);
	$mutated = substr($original, 0, $p['start']) . $p['text'] . substr($original, $p['end'] + 1);
	write_fresh($path, $mutated);
	try {
		exec('php -l ' . escapeshellarg($path) . ' >/dev/null 2>&1', $lintOut, $lintRc);
		if ($lintRc !== 0) {
			$result = 'INVALID';
			$red = '';
			$invalid++;
		} else {
			$sel = null;
			if ($selIndex !== null && str_contains($p['name'], '::')) {
				$short = substr(strrchr('\\' . explode('::', $p['name'])[0], '\\'), 1);
				if (!array_key_exists($short, $selCache)) {
					$picked = select_tests($short, $selIndex[0], $selIndex[1], (int) $opt['select-depth']);
					$selCache[$short] = $picked === null ? null : selection_config($copy, $testCmd, $picked);
					fwrite(STDERR, "mutate-engine: select {$short} → " . ($picked === null ? 'полный прогон' : count($picked) . ' тест-файлов') . "\n");
				}
				$sel = $selCache[$short];
			}
			if ($sel !== null) {
				write_fresh($copy . '/' . $sel[0], $sel[2]);
				try {
					[$rc, $out] = run_tests($copy, $tmpdir, $cacheFile, $testCmd, $timeout, false);
				} finally {
					write_fresh($copy . '/' . $sel[0], $sel[1]);
				}
			} else {
				$rc = 0;
				$out = [];
			}
			if ($sel === null || $rc === 0) {
				// зелёный на выборке не доказывает «никто не замечает» — подтверждаем полным прогоном
				[$rc, $out] = run_tests($copy, $tmpdir, $cacheFile, $testCmd, $timeout, false);
			}
			$red = '';
			foreach ($out as $line) {
				if (preg_match('/^1\) (.+)$/', $line, $m)) {
					$red = $m[1];
					break;
				}
			}
			if ($rc === 0) {
				$result = 'SURVIVED';
				$survived++;
			} else {
				$result = $rc === 124 ? 'CAUGHT(timeout)' : 'CAUGHT';
			}
		}
	} finally {
		write_fresh($path, $original);
	}
	$row = [$p['file'], $p['name'], $p['kind'], (string) $p['line'], $p['detail'], $result, $red];
	$rows[] = $row;
	if ($tsv) {
		fwrite($tsv, implode("\t", $row) . "\n");
	}
	if ($result !== 'CAUGHT' && $result !== 'CAUGHT(timeout)') {
		echo implode("\t", $row), "\n";
	}
}
$minutes = round((microtime(true) - $startedAt) / 60, 1);
$caught = $total - $survived - $invalid;
$exCount = count($excluded);
printf("mutate-engine: scope=%s мутаций=%d поймано=%d SURVIVED=%d INVALID=%d исключено=%d минут=%s режим=%s\n", $opt['scope'], $total, $caught, $survived, $invalid, $exCount, $minutes, $opt['mode']);
$code = $survived > 0 ? EXIT_SURVIVED : EXIT_OK; // MUT-EXIT: SURVIVED = нарушение (код 1)
$report = false;
if ($code === EXIT_SURVIVED && $opt['mode'] === 'report') {
	$code = EXIT_OK;
	$report = true;
}
$exNote = $exCount > 0 ? "; исключено по закрытому списку: {$exCount}" : '';
$reason = $survived === 0
	? "все {$caught} мутаций пойманы{$exNote}"
	: ($report ? "ОТЧЁТ: выжило {$survived} из {$total} (шаг не блокирует)" : "выжило {$survived} из {$total}: строки, которых не замечают тесты Free") . ($survived === 0 ? '' : $exNote);
result_line($code, $reason);
$summary = "### Т10 мутационная приёмка: " . ($survived === 0 ? 'ЗЕЛЁНО' : ($report ? 'ОТЧЁТ (не блокирует)' : 'КРАСНЫЙ')) . "\n\n"
	. "| мутаций | поймано | выжило | INVALID | исключено | минут | режим |\n|---|---|---|---|---|---|---|\n"
	. "| {$total} | {$caught} | {$survived} | {$invalid} | {$exCount} | {$minutes} | {$opt['mode']} |\n";
if ($exCount > 0) {
	$summary .= "\n**Исключено по закрытому списку** (не молча):\n\n";
	foreach ($excluded as $x) {
		$summary .= "- `{$x['row']['name']}` строка {$x['row']['line']} ({$x['row']['kind']}) — {$x['reason']}; утвердил: {$x['approved_by']}\n";
	}
}
if ($survived > 0) {
	$summary .= "\n**Выжившие мутации** (строка, которой не пользуется ни один тест Free):\n\n";
	foreach ($rows as $r) {
		if ($r[5] === 'SURVIVED') {
			$summary .= "- `{$r[0]}:{$r[3]}` `{$r[1]}` — {$r[4]}\n";
		}
	}
}
step_summary($summary);
if ($opt['json'] !== null) {
	$json = ['scope' => $opt['scope'], 'mode' => $opt['mode'], 'rc' => $code, 'reason' => $reason, 'mutants' => $total, 'caught' => $caught,
		'survived' => $survived, 'invalid' => $invalid, 'excluded' => $exCount, 'minutes' => $minutes,
		'rows' => array_map(static fn (array $r): array => ['file' => $r[0], 'function' => $r[1], 'mutation' => $r[2], 'line' => (int) $r[3], 'detail' => $r[4], 'result' => $r[5], 'red_test' => $r[6]], $rows)];
	file_put_contents($opt['json'], json_encode($json, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
}
exit($code);

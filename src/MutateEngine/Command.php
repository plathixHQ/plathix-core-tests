<?php

declare(strict_types=1);

namespace Plathix\DevBin\MutateEngine;

use PhpParser\ParserFactory;
use Plathix\DevBin\Runnable;

/**
 * mutate-engine — Т10: приёмка «строка нужна Free сейчас» (standards/free-pro-boundary-standard.md §1).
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
final class Command implements Runnable
{
	public const EXIT_OK       = 0;
	public const EXIT_SURVIVED = 1;
	public const EXIT_CANNOT   = 2;

	public function run(array $args, $out, $err): int
	{
		$report = new Report($out, $err);
		$tree   = null;
		try {
			$o = Options::parse($args);
			$this->checkEnvironment($o);
			return $this->execute($o, $report, $out, $err, $tree);
		} catch (CannotRun $e) {
			return $report->cannot($e);
		} finally {
			$tree?->cleanup();
		}
	}

	/** @throws CannotRun */
	private function checkEnvironment(Options $o): void
	{
		if (!is_file($o->root . '/vendor/autoload.php')) {
			throw new CannotRun("нет {$o->root}/vendor/autoload.php (php-parser) — не plugin-контекст Free");
		}
		require_once $o->root . '/vendor/autoload.php';
		if (!class_exists(ParserFactory::class)) {
			throw new CannotRun('нет nikic/php-parser в vendor Free');
		}
		if ($o->testCmd === null && !is_file($o->root . '/vendor/bin/phpunit')) {
			throw new CannotRun('нет vendor/bin/phpunit в корне Free');
		}
		foreach (['rsync', 'timeout'] as $bin) {
			if (trim((string) shell_exec('command -v ' . $bin)) === '') {
				throw new CannotRun("нет {$bin} (NO_DEP)");
			}
		}
	}

	/**
	 * @param resource $out
	 * @param resource $err
	 * @throws CannotRun
	 */
	private function execute(Options $o, Report $report, $out, $err, ?TreeCopy &$tree): int
	{
		$testCmd = $o->testCmd ?? 'php vendor/bin/phpunit';
		if ($o->skipTests !== null) {
			// Тесты, красные в копии без мутаций по причине, не связанной с движком (порядок обхода каталога и т. п.).
			$testCmd .= ' --filter ' . escapeshellarg('/^(?!.*(?:' . $o->skipTests . ')).*$/');
		}

		[$plan, $excluded] = (new Planner($o, (new ParserFactory())->createForNewestSupportedVersion()))->plan();

		$tsv = $o->out !== null ? fopen($o->out, 'w') : null;
		if ($o->out !== null && $tsv === false) {
			throw new CannotRun("не открыть --out {$o->out}");
		}
		if ($tsv) {
			fwrite($tsv, "file\tfunction\tmutation\tline\tdetail\tresult\tred_test\n");
		}
		if ($plan === []) {
			fwrite($out, "mutate-engine: в scope '{$o->scope}' нет функций движка для мутации — проверять нечего\n");
			$report->resultLine(self::EXIT_OK, 'нет функций движка в scope — проверять нечего');
			$report->stepSummary("### Т10 мутационная приёмка: нечего проверять\n\nВ scope `{$o->scope}` нет функций движка.");
			return self::EXIT_OK;
		}
		if ($o->list) {
			foreach ($plan as $p) {
				fwrite($out, sprintf("%s\t%s\t%s\t%d\t%s\n", $p['file'], $p['name'], $p['kind'], $p['line'], $p['detail']));
			}
			fwrite($out, sprintf("mutants: %d\n", count($plan)));
			return self::EXIT_OK;
		}

		$tree = new TreeCopy($o->root, $o->keepCopy);
		$tree->prepare();
		$runner = new TestRunner($tree, $testCmd);

		// База: тесты в копии обязаны быть зелёными — иначе красный мутант ничего не доказывает.
		if (!$o->skipBaseline) {
			[$baseRc, $baseOut] = $runner->run(1800, true);
			if ($baseRc !== 0) {
				throw new CannotRun("тесты в копии без мутаций красные (rc={$baseRc}) — мутации ничего не докажут:\n" . implode("\n", array_slice($baseOut, -15)), false);
			}
		}

		// --- прогон мутаций ---
		$mutants   = new MutantRunner($o, $tree, $runner, $testCmd, $err);
		$startedAt = microtime(true);
		$rows      = [];
		foreach ($excluded as $x) {
			$r      = [$x['row']['file'], $x['row']['name'], $x['row']['kind'], (string) $x['row']['line'], $x['row']['detail'], 'EXCLUDED', $x['reason'] . ' (утвердил: ' . $x['approved_by'] . ')'];
			$rows[] = $r;
			if ($tsv) {
				fwrite($tsv, implode("\t", $r) . "\n");
			}
		}
		$survived = 0;
		$total    = 0;
		$invalid  = 0;
		foreach ($plan as $p) {
			$total++;
			['result' => $result, 'red' => $red] = $mutants->evaluate($p);
			if ($result === 'INVALID') {
				$invalid++;
			} elseif ($result === 'SURVIVED') {
				$survived++;
			}
			$row    = [$p['file'], $p['name'], $p['kind'], (string) $p['line'], $p['detail'], $result, $red];
			$rows[] = $row;
			if ($tsv) {
				fwrite($tsv, implode("\t", $row) . "\n");
			}
			if ($result !== 'CAUGHT' && $result !== 'CAUGHT(timeout)') {
				fwrite($out, implode("\t", $row) . "\n");
			}
		}
		$minutes = round((microtime(true) - $startedAt) / 60, 1);
		return $this->finish($o, $report, $out, $rows, $excluded, $total, $survived, $invalid, $minutes);
	}

	/**
	 * @param resource                                                            $out
	 * @param list<list<string>>                                                  $rows
	 * @param list<array{row:array<string,mixed>,reason:string,approved_by:string}> $excluded
	 */
	private function finish(Options $o, Report $report, $out, array $rows, array $excluded, int $total, int $survived, int $invalid, float $minutes): int
	{
		$caught  = $total - $survived - $invalid;
		$exCount = count($excluded);
		fwrite($out, sprintf("mutate-engine: scope=%s мутаций=%d поймано=%d SURVIVED=%d INVALID=%d исключено=%d минут=%s режим=%s\n", $o->scope, $total, $caught, $survived, $invalid, $exCount, $minutes, $o->mode));
		$code   = $survived > 0 ? self::EXIT_SURVIVED : self::EXIT_OK; // MUT-EXIT: SURVIVED = нарушение (код 1)
		$report_ = false;
		if ($code === self::EXIT_SURVIVED && $o->mode === 'report') {
			$code    = self::EXIT_OK;
			$report_ = true;
		}
		$exNote = $exCount > 0 ? "; исключено по закрытому списку: {$exCount}" : '';
		$reason = $survived === 0
			? "все {$caught} мутаций пойманы{$exNote}"
			: ($report_ ? "ОТЧЁТ: выжило {$survived} из {$total} (шаг не блокирует)" : "выжило {$survived} из {$total}: строки, которых не замечают тесты Free") . $exNote;
		$report->resultLine($code, $reason);
		$summary = "### Т10 мутационная приёмка: " . ($survived === 0 ? 'ЗЕЛЁНО' : ($report_ ? 'ОТЧЁТ (не блокирует)' : 'КРАСНЫЙ')) . "\n\n"
			. "| мутаций | поймано | выжило | INVALID | исключено | минут | режим |\n|---|---|---|---|---|---|---|\n"
			. "| {$total} | {$caught} | {$survived} | {$invalid} | {$exCount} | {$minutes} | {$o->mode} |\n";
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
		$report->stepSummary($summary);
		if ($o->json !== null) {
			$json = ['scope' => $o->scope, 'mode' => $o->mode, 'rc' => $code, 'reason' => $reason, 'mutants' => $total, 'caught' => $caught,
				'survived' => $survived, 'invalid' => $invalid, 'excluded' => $exCount, 'minutes' => $minutes,
				'rows' => array_map(static fn (array $r): array => ['file' => $r[0], 'function' => $r[1], 'mutation' => $r[2], 'line' => (int) $r[3], 'detail' => $r[4], 'result' => $r[5], 'red_test' => $r[6]], $rows)];
			file_put_contents($o->json, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
		}
		return $code;
	}
}

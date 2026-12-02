<?php

declare(strict_types=1);

namespace Plathix\DevBin\TokenEquivalence;

use Plathix\DevBin\Runnable;
use Plathix\DevBin\Support\CoreBin;
use Plathix\DevBin\Support\Process;
use Plathix\DevBin\Support\TreeFiles;

/**
 * Доказательство «вырезание комментариев не меняет код»: `verify-token-equivalence <корень репозитория>`.
 *
 * Каждый `src/**.php` и `resources/css/**.css` репозитория пропускается через вырезатель `core-bin`; поток токенов PHP,
 * HTML и JS-зон (при наличии лексера Peast в `vendor/autoload.php` продукта), а для CSS — текст без комментариев и
 * пробелов, должен остаться тем же. Любое различие — находка (файл и первая расходящаяся строка).
 * Вырезатель можно подменить (конструктор) — так тесты доказывают, что проверка вообще видит порчу кода.
 * Выход: 0 — токены сохранены; 1 — расхождения; 2 — честно проверить нельзя (нет файлов, вырезатель не отработал).
 */
final class Command implements Runnable
{
	/** @var callable(string,string):int|null */
	private $stripper;

	/** @param callable(string,string):int|null $stripper (каталог, путь автозагрузки) → код выхода; по умолчанию команда `core-bin` */
	public function __construct(?callable $stripper = null)
	{
		$this->stripper = $stripper;
	}

	public function run(array $args, $out, $err): int
	{
		if (count($args) !== 1 || ! is_dir($args[0])) {
			fwrite($err, "Usage: verify-token-equivalence <корень репозитория>\n");
			return 2;
		}
		$root     = rtrim($args[0], '/');
		$autoload = $root . '/vendor/autoload.php';
		$lexer    = false;
		if (is_file($autoload)) {
			require_once $autoload;
			$lexer = class_exists(\Peast\Peast::class);
		}
		$work = sys_get_temp_dir() . '/plx-tokeq-' . bin2hex(random_bytes(5));
		try {
			$php = array_values(array_filter(TreeFiles::listAll($root . '/src'), static fn (string $r): bool => str_ends_with($r, '.php')));
			$css = array_values(array_filter(is_dir($root . '/resources/css') ? TreeFiles::listAll($root . '/resources/css') : [], static fn (string $r): bool => str_ends_with($r, '.css')));
			if ($php === []) {
				fwrite($err, "FAIL: no PHP files found under {$root}/src — nothing to prove.\n");
				return 2;
			}
			mkdir($work . '/src', 0700, true);
			mkdir($work . '/css', 0700, true);
			Process::run([ 'cp', '-a', $root . '/src/.', $work . '/src/' ]);
			if (is_dir($root . '/resources/css')) {
				Process::run([ 'cp', '-a', $root . '/resources/css/.', $work . '/css/' ]);
			}
			foreach ([ $work . '/src', $work . '/css' ] as $dir) {
				if ($this->strip($root, $dir, $autoload) !== 0) {
					fwrite($err, "verify-token-equivalence: вырезатель комментариев не отработал над {$dir}\n");
					return 2;
				}
			}
		} catch (\RuntimeException $e) {
			fwrite($err, 'verify-token-equivalence: ' . $e->getMessage() . "\n");
			return 2;
		} finally {
			// каталог нужен до сравнения ниже, поэтому удаляется в конце
		}
		$bad = [];
		foreach ($php as $rel) {
			$before = Filter::php((string) file_get_contents($root . '/src/' . $rel), $lexer);
			$after  = Filter::php((string) file_get_contents($work . '/src/' . $rel), $lexer);
			if ($before !== $after) {
				$bad[] = "FAIL: token stream changed by comment strip: src/{$rel}" . $this->firstDifference($before, $after);
			}
		}
		foreach ($css as $rel) {
			if (Filter::css((string) file_get_contents($root . '/resources/css/' . $rel)) !== Filter::css((string) file_get_contents($work . '/css/' . $rel))) {
				$bad[] = "FAIL: CSS content changed by comment strip: resources/css/{$rel}";
			}
		}
		TreeFiles::remove($work);
		foreach ($bad as $line) {
			fwrite($err, $line . "\n");
		}
		if ($bad !== []) {
			fwrite($err, 'RED: token equivalence violated (checked ' . count($php) . ' PHP files, ' . count($css) . " CSS files).\n");
			return 1;
		}
		fwrite($out, 'token equivalence holds (checked ' . count($php) . ' PHP files, ' . count($css) . ' CSS files' . ( $lexer ? '' : '; JS zones skipped: no lexer' ) . ").\n");
		return 0;
	}

	private function strip(string $root, string $dir, string $autoload): int
	{
		if ($this->stripper !== null) {
			return ( $this->stripper )($dir, $autoload);
		}
		return Process::run([ 'node', CoreBin::script('strip-comments', $root), $dir, '--autoload=' . $autoload ])['code'];
	}

	private function firstDifference(string $before, string $after): string
	{
		$a = explode("\n", $before);
		$b = explode("\n", $after);
		foreach ($a as $i => $line) {
			if (( $b[ $i ] ?? null ) !== $line) {
				return "\n  first difference at token line " . ( $i + 1 ) . ': «' . $line . '» → «' . ( $b[ $i ] ?? '(end)' ) . '»';
			}
		}
		return '';
	}
}

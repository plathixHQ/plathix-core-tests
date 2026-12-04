# Спецификация

## Project Brief
- goal: проверка `mutate-engine` живёт в core-tests, а не в Canon.
- scope: `src/MutateEngine/engine.php` (перенос без изменения поведения), `bin/mutate-engine`, `composer.json`, `tests/MutateEngineTest.php`.
- non-goals: переписывание движка на классы; смена его аргументов или кодов выхода (0 — все пойманы, 1 — выжили, 2 — не смог).
- affected surfaces: Canon `standards/free-pro-boundary-standard.md` (ссылка на исполнителя), Canon `tests/test_mutate_engine.py` (удаляется).
- acceptance/proof: тот же набор отказов, что у Python-теста (13 проверок), на фикстуре с vendor Free; диверсия D-MUT10.
- known risks: тест требует vendor Free (php-parser, phpunit); без него — явный пропуск.

## Architecture Gate — Decisions For This Package
- ownership boundaries: проверка = core-tests; Free/PRO только вызывают `vendor/bin/mutate-engine <корень Free>`.
- public contracts: аргументы и коды выхода движка без изменений; запуск — `mutate-engine` вместо `php bin/free/mutate-engine.php`.
- product invariants: исходное дерево не меняется при любом выходе (правки в копии).
- non-goals: см. Project Brief. Статус `confirmed` (перенос по решению владельца: «ей место в тестах»).
- proof strategy: phpunit на фикстуре; диверсия D-MUT10 (`// MUT-EXIT` заменяется на `EXIT_OK`) — тест обязан заметить.
- rejected alternatives: перепись на классы сейчас — отклонена (риск расхождения вердиктов, нет требования; [PENDING] в open-questions).

## Existing-Primitive Reuse Check
| term queried | result | verdict |
|---|---|---|
| mutate | только Canon `bin/free/mutate-engine.php` | единственный |
| mutation | тот же файл | единственный |
| survived | тот же файл | единственный |
| mutant | тот же файл + его Python-тест | единственный |
- decision: переносится единственная реализация.

## Sabotage plan (гейт переезжает)
- плохой вход: неверные scope/mode/функция из списка не найдена — код 2; выжившие — код 1.
- NO_DEP: каталог без vendor/php-parser — код 2.
- мутация: D-MUT10 (SURVIVED перестаёт быть нарушением) — тест краснеет.

## Packaging Input Resolution Record
- explicit from discussion: перенос в тесты, если не нужен в Canon (владелец, 04.12).
- inferred from existing artifacts/code: имя команды `mutate-engine`, расположение `src/MutateEngine`.
- blocked / unresolved: none.

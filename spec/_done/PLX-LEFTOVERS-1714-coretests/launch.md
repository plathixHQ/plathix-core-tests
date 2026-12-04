# PLX-LEFTOVERS-1714-coretests — запуск

Issue #1714, acceptance 3 («в Canon не осталось копий переписанного»). Остаток Canon `bin/free`, `bin/pro`: движок мутационной
приёмки `mutate-engine.php` — проверка на PHP, ей место в core-tests. Читать: `spec.md`, `tasks.md`, `open-questions.md`,
`parity-record.md`. Порядок доставки: этот пакет → Free/PRO (данные, текст ошибки) → Canon (удаление) последним.
Push/PR — только по слову владельца.

## Entry Path Record
- путь: прямой пакет — причина и контур явны из артефактов (разбор в чате: что лежит в `Canon/bin/free|pro`, кто читает).
- свежесть acceptance: 1 и 2 — доставлено (Free #1772, PRO #38, Canon FINAL2, core-bin, core-tests); 3 — live (остаток в
  `Canon/bin/free|pro`); scope-пункт 6 (хуки `pre-push`) — already-resolved: хуки остались в Canon как запускатели
  `git_hooks.py` (процесс и хуки — владелец Canon), пакет HOOKSWITCH.

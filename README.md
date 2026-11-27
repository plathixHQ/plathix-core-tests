# dev-bin

Command-line checks and build helpers for the Plathix plugins, written in PHP.

## Requirements

PHP 8.1 or newer, `ext-mbstring`, Composer.

## Checks

| Command | What it does |
|---|---|
| `bin/check-internal-ref-seam <path>...` | Reports comment lines that would be left ragged once their internal reference tag is removed. Exit 0: none, 1: at least one, 2: usage error. |

## Development

```bash
composer install
composer test   # phpunit
composer stan   # phpstan, level 8
```

Every `*Test.php` under `tests/` is picked up automatically. Skipped, risky and warning tests fail the run.

## License

GPL-3.0-or-later. See `LICENSE`.

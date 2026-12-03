# plathix-core-tests

Command-line checks and build helpers for the Plathix plugins, written in PHP.

## Requirements

PHP 8.1 or newer, `ext-mbstring`, Composer.

## Checks

| Command | What it does |
|---|---|
| `bin/check-internal-ref-seam <path>...` | Reports comment lines that would be left ragged once their internal reference tag is removed. Exit 0: none, 1: at least one, 2: usage error. |
| `bin/check-keys <repo>` | `plathix_*` transient and cache keys are not written as literals in calls or assigned outside the keys owner. |
| `bin/check-php81-compat <repo> [file...]` | No PHP 8.2-only constructs (readonly classes, DNF types, standalone null/true/false types). |
| `bin/check-safehtml-echo-gate <repo>` | No direct echo of `wp_kses()` results and no `: string` function returning one. |
| `bin/check-i18n-duplicate-translator-comments (--repo=<repo> \| <dir>...)` | One msgid does not carry two different translator comments. |
| `bin/check-no-new-test-mask-guards <repo>` | No new `function_exists()` / `class_exists()` guards in tests outside the allow-list and baseline. |
| `bin/find-managed-place-exit --free-root=<Free> <repo>` | A managed place path never leaves its owner. |
| `bin/check-suppression-justification <repo> [range]` | Every new `phpcs:ignore` / `phpcs:disable` carries a reason. |
| `bin/class-H1a <pro-root> <free-src>` | PRO does not consume a Free symbol that does not exist. |
| `bin/check-option-write-orphans <repo>` | No option or transient is written without a reader. |
| `bin/check-published-bin-comments <script> <bin-dir>...` | Comments of published scripts do not name PRO. |
| `bin/wp-cli-command-list <dir>` | Resolves WP-CLI subcommands from source. |
| `bin/verify-wp-cli-commands <repo> <zip>` | WP-CLI subcommands of the built archive (`<slug>/src/`) equal those of the source (`src/`): the build strips comments, and a lost `@subcommand` docblock renames a subcommand silently. Both sides go through the same independent resolver. Exit 1: lists differ (`-`/`+` lines); 2: no subcommands in the source, no archive or no PHP under the slug. |
| `bin/verify-release-version <repo> <zip\|stage-dir> X.Y.Z` | Checks the version in a built artifact is the clean `X.Y.Z` in the main-file header, the version constant and (for products with a WordPress.org readme) `Stable tag`; readme not above 10000 bytes. Constant and readme rules come from the product profile. Exit 1: mismatch; 2: cannot check (bad arguments, no profile, missing file). |
| `bin/verify-zip-composition <repo> <zip>` | Checks a built ZIP against the product's `bin/zip-profile.json` and the repository's `composer.lock`: blocked paths and dev/build-only roles must be absent, required files and patterns present, every file must be allow-listed (exact files, allowed directories, runtime vendor by lock content), no zero-byte JS and (when required) some JS in `assets/js`. All findings are printed. Exit 1: findings; 2: cannot check (no profile or ZIP, bad regex). |
| `bin/verify-zip-content <zip\|stage-dir>` | Sweeps the text files of a built artifact (not vendor, `.mo`, `.min.js`, `.map`, binaries) for AI-tooling names and internal IPv4 addresses (10/8, 172.16/12, 192.168/16, 127/8). Public addresses and `localhost` are not looked for. Exit 1: findings (`file:line`); 2: artifact cannot be opened. |
| `bin/verify-zip-forbidden <zip\|stage-dir> <rules.json> [--kind=test\|release]` | Sweeps a built artifact against a list of forbidden patterns given as data (`id`, PCRE `pattern`, `hint`, `mode` all/code, `skip_paths`, `exclude_files`, `skip_in_test`, `only_paths`, `skip_line_pattern`). The rules live with the caller, not here. Exit 1: findings (`[id] file:line: hint`); 2: no rules, bad regex or no artifact. |
| `bin/check-canon-ownership <canon-root>` | Checks the Canon documents: the four standards are the only canonical owners (`Type: standard`, `Canonical owner: yes`), the skills are not (`Type: skill`, `Canonical owner: no`, `Process owner: issue-resolution-loop.md`), the Decision Routing lines exist, no skill keeps an un-routed policy choice. Exit 1: violations (one line each); 2: not a Canon root. |
| `bin/check-near-duplicates <canon-root> --pairs <N> [--exclude-form]` | Report-only: pairs of `standards|skills|loops/*.md` sharing at least N identical normalized lines; `--exclude-form` first drops the Document Contract section, headings, code fences, table dividers, navigation links and list-introducing labels. Exit 0: report built; 2: bad arguments or not a Canon root. |
| `bin/check-dispatcher-copies [--reference <reference>] <admission.yml copy>` | The delivery dispatcher copy in `admission.yml` must not drift from the reference (default `.github/workflows/admission.yml`): the pick/build/fast-forward/delete/finish steps, the pick/build/publish/finish job headers, `on:`, `concurrency:`, `permissions:` (only `issues: write` may be added), the job set and the `admission-verdict` logic. Exit 1: drift (with a diff); 2: usage or the reference lacks an object. |
| `bin/check-contract-lint <canon-root> --mode=report|block` | Structure of the `## Document Contract` section in `skills/`, `standards/`, `loops/`, `skeptics/`: required fields by document type, a single `Canonical owner`, `Status` (`deprecated` needs `Replaced by`, `historical` needs `## History`), existing targets and anchors of relative `*.md` links. `report` always exits 0; `block` exits 1 on any violation or a document without a contract; 2: bad arguments or no directory. |
| `bin/check-internal-ref-format [<repo-root>]` | Format of the internal reference tag in staged files (`git show :path`, not the working tree): an empty tag, a tag not closed on its line, nested parentheses. Exit 1: violations (`pre-commit: path:line:text`); 2: git failed. |
| `bin/check-tree-sweep <dir> <rules.json> [--allowlist=<file>]` | Sweeps a tree for classes of patterns given as data: each class has a message, a regular expression, rg globs (named sets with `@set`, `{root}` = the directory name), flags (`pcre2`, `ignore_case`, `hidden`, `no_ignore`), a per-line opt-out against the allowlist (`path<TAB>line text` pairs, path relative to the tree) and a print limit. Search is `rg`, so its file selection is the contract; every class runs, and a class decides on the exit code and a non-empty hit list together. Exit 1: matches; 2: cannot judge (no files, unreadable or empty rules, no `rg`, a failed search, unreadable allowlist). |
| `bin/verify-snapshot-composition <stage> <publish-profile>` | Checks that a public-mirror snapshot holds only what the publication profile declares: every entry is a regular file (a symlink or special file with a legal name would pass by name), lies under `snapshot_paths`, a `generated` key or `bin/`, and not under `exclude_paths` or `purge`. All violations are listed. Exit 1: violations; 2: cannot judge (no snapshot, no files, unreadable profile). |
| `bin/check-route-marker` | Reads an issue body from stdin; exit 0 when it carries one of the three route markers as a whole line (`Root-Cause-Ref: #N`, `Distinct-Root-Cause-Evidence: …`, `New-Root-Cause: true`), 1 otherwise. |
| `bin/check-js-ticket-leak <repo> [<diff-range>]` | Added lines of `resources/js/**.js` (not `__tests__`) must not carry a package id or issue number outside a JS comment: the minifier strips comments but not string or template literals. Default range: the index. Exit 1: leaks; 2: git failed. |
| `bin/check-css-flat-root <repo> <file> [<diff-range>]` | A new multi-word `.plathix-word-word` class in the added lines must already occur in the tracked `*.css`/`*.php`/`*.js` of the base state (`HEAD`, or the left side of the range). One-word roots pass; the `--` modifier is dropped. Exit 1: new flat class; 2: git failed. |
| `bin/php81-lint [<file> ...]` | Real parse of PHP on the minimum supported version: the staged (index) version of each file goes through `php8.1 -l`, so syntax newer than 8.1 is rejected by the interpreter itself, not by a list of patterns. No arguments: every staged `*.php` except `vendor/`. Interpreter: `PLX_PHP81` or `php8.1` from PATH; without it (or when it is not 8.1) exit 2, never a silent pass. Exit 1: syntax error. |
| `bin/verify-zip-built-assets <repo> <zip>` | Checks that what the repository tree defines is in the built ZIP, by `bin/zip-profile.json` flags: every webpack entry (read by node from `webpack.config.js`; unreadable or entry-less config is a refusal) as `assets/js/<entry>.js` or `assets/css/<entry>.css`; every `resources/css/*` file as `assets/css/<file>`; every `static/img/**` file. Exit 1: something missing; 2: cannot check. |
| `bin/verify-artifact-authenticity <repo> <artifact-dir> --version=X.Y.Z` | Compares every file of a built tree with the reference from `git HEAD` (comments stripped by `core-bin`), not with the tree itself. Allowed differences: the stamped version (header, version constant, `Stable tag` per the product profile); with `scoper` in `bin/zip-profile.json`, `src/**.php` are compared with the HEAD blob re-run through php-scoper. An untracked file must be in `generated_paths` or be runtime vendor from `composer.lock`. Trailing newlines are not compared. All differences are printed. Exit 1: differences; 2: cannot check (profile, git, stripper, scoper). |
| `bin/verify-scoper-autoload <stage-dir> [--allow=NAME]...` | Every `function_exists('name')` in `vendor/scoper-autoload.php` must be an allowed alias (default `sysexit`): a global alias that matches a WordPress core function would replace it at runtime. No such file: nothing to check. Exit 1: leaked names; 2: bad arguments. |
| `bin/verify-no-cyrillic <dir> [--exempt=PATH]...` | No text file of the directory (the staged `bin/` of the public snapshot) may contain Cyrillic; named exemptions (`--exempt`) skip a path. Binary and non-UTF-8 files are not scanned. Exit 1: findings with file and line; 2: no directory. |
| `bin/verify-phpcs-ignore-scoper-safety <repo> --fast [files...] \| --full` | A `phpcs:ignore` is tied to its line, and php-scoper's AST reprint loses or moves a trailing one. `--fast`: no `// phpcs:ignore` at the end of a code line in `src/` (a separate line before the statement and `<?php // phpcs:ignore` are fine). `--full`: every `phpcs:ignore` of `src/` survives a real php-scoper reprint of `git HEAD` (comments not stripped) with the same count and bound to the same code. Not applicable without `scoper.inc.php`. Exit 1: findings; 2: cannot check (no php-scoper, vendor/enshrined, git). |
| `bin/verify-token-equivalence <repo>` | Proof that comment stripping does not change the code: every `src/**.php` and `resources/css/**.css` goes through the `core-bin` stripper; the significant PHP tokens, the HTML without comments, the JS-zone tokens (when the product's Peast lexer is available) and the CSS text must stay the same. The stripper is injectable in tests, which prove the check sees spoiled code. Exit 1: differences; 2: cannot judge. |
| `bin/check-test-isolation <repo> [tests-dir]` | Runs every `*Test.php` through phpunit on its own, each with a private temp dir. Catches tests that pass only in the full run and tests that leave files in their temp dir. Exit 0: clean, 1: a file fails alone (run stops) or leaves residue, 2: cannot run (no phpunit, no tests dir). |
| `bin/find-orphan-vendor-files <stage> <classmap.php> <psr4.php> <installed.json> <pkg>...` | Lists `.php` files inside prod vendor packages that no composer autoload mode reaches (one `vendor/<pkg>/<path>` per line; empty = all covered). Findings do not change the exit code; exit 2: input files missing or unreadable. |
| `bin/check-i18n-completeness [--report-stale-baseline\|--list-new] <po> <baseline>` | Fails on translated-catalog debt not listed in the baseline: untranslated entries, partly filled plural forms, and "glued" translations (two variants in one string). `--report-stale-baseline` lists baseline lines already translated; `--list-new` prints new debt and exits 0. Pure PHP, no gettext tools. Exit 2: no file, bad arguments, plurals without `nplurals`. |

Every gate exits 0 when clean, 1 on findings, 2 when the check cannot honestly run.

## Development

```bash
composer install
composer test        # phpunit (runs against ../Free and ../Pro)
composer stan   # phpstan, level 8
```

Every `*Test.php` under `tests/` is picked up automatically. Skipped, risky and warning tests fail the run.

## License

GPL-3.0-or-later. See `LICENSE`.

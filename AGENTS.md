# Vaulter Editor Pro

Review, anchored comments, approvals, revision retention, compare, and DOCX exchange monorepo for Vaulter (PHP 8.5–8.6, Laravel 13, PostgreSQL 18–19 / MySQL 9.7 / SQLite, Node 26).

## Find the owner first

1. Check `git status` and preserve unrelated work.
2. Package ownership (`packages/`):
   - `contracts` (`Vaulter\EditorPro\Contracts\`) — shared `#[Api]`/`#[Spi]` interfaces and DTOs only; zero `#[Internal]` or Eloquent leaks.
   - `review` (`Vaulter\EditorPro\Review\`) — anchored comments, suggestions, pins, holds, approvals, and Office mirror contracts (`Vaulter\EditorPro\Review\Contracts\*` — imported directly by `vaulter-ai/packages/documents`, never move or rename).
   - `exchange` (`Vaulter\EditorPro\Exchange\`) — DOCX import/export jobs, releases, ZIP guards, and Node runtime bridge.
   - `docx` (`@vaulter/editor-pro-docx`) — Node CLI for TipTap ↔ DOCX conversion.
   - `vue` (`@vaulter/editor-pro-vue`) — Vue 3 editor components.
3. Read [docs/agents/README.md](docs/agents/README.md) for the exact task map and verification matrix before making non-trivial edits.
4. Never read generated/lock files whole (`composer.lock`, `package-lock.json`, `packages/docx/dist/**`).

## Boundaries

- Keep internal helpers **per-package** (`Review\Support\*`, `Exchange\Support\*`). Cross-package `#[Internal]` imports are forbidden (`BoundaryAndPolicyTest`, `ExchangeBoundaryAndPolicyTest`).
- Never create directories named `Helpers`, `Utils`, `Common`, `Misc`, or `Traits`; never add `@phpstan-ignore`, `@psalm-suppress`, or test `->skip()` (`scripts/ci/engineering-rails.py`).
- Route DB work through `VaulterDatabase` and enforce driver-specific BIGINT bounds in lookups (`ReviewLookup::fitsKey()`, `ExchangeLookup::fitsKey()`).
- Keep `packages/review/src/Contracts/*` and `SuggestionOperations`/`TextSuggestionInput` BC-safe for `vaulter-ai`.
- Never commit personal agent state (`.claude/`, `.codex/`, `.cursor/`, `.gemini/`, `CLAUDE.md`).

## Verify

Always invoke PHP tools with `/usr/bin/php8.5` when system `php` is 8.6 without matching extensions.

```bash
/usr/bin/php8.5 /usr/local/bin/composer validate --strict
python3 scripts/ci/engineering-rails.py --self-test && python3 scripts/ci/engineering-rails.py --root .
/usr/bin/php8.5 vendor/bin/pint --test
/usr/bin/php8.5 vendor/bin/phpstan analyse -c phpstan.neon.dist --memory-limit=1G --no-progress
/usr/bin/php8.5 vendor/bin/rector process --dry-run
/usr/bin/php8.5 /usr/local/bin/composer test:parallel
```

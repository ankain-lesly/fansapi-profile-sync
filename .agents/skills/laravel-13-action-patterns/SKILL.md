---
name: laravel-13-action-patterns
description: >-
  Use this skill when implementing or testing Laravel 13 Actions, readonly DTOs,
  atomic Eloquent upserts/revision guards, SQLite concurrency safety, or Laravel
  Scout Searchable models in the FansAPI profile-sync codebase.
---

# Laravel 13 Action, DTO & Persistence Patterns

## 1. Action Pattern
- Place each use case in `app/Actions/` with a single public `execute(...)` method.
- Keep constructors limited to explicit dependencies (contracts, loggers, or child actions).
- Return typed `readonly` result DTOs rather than associative arrays.

## 2. Readonly DTOs & Validation Boundary
- Define immutable `final readonly class` DTOs in `app/Data/`.
- Parse and validate all external payloads inside a dedicated parser/DTO factory **before** touching Eloquent models.
- Never allow invalid payloads to fall back to default numeric values (e.g. `0`).

## 3. Atomic Persistence & Revision Monotonicity (SQLite-Safe)
- Enforce uniqueness at the database layer (unique index on account/profile identifier) to prevent duplicate rows under concurrent execution.
- Use `DB::transaction(...)` with a conditional update guard (`WHERE revision IS NULL OR revision < :incoming_revision`) so an older revision arriving late cannot overwrite newer accepted data.
- Keep attempt tracking (`last_attempted_at`), success tracking (`last_succeeded_at`), and failure tracking (`last_failed_at`, `last_error`) as separate columns updated independently based on outcome.

## 4. Laravel Scout (`database` Driver)
- Add `Laravel\Scout\Searchable` to `Profile` and define a minimal `toSearchableArray()` exposing only searchable profile fields (never secrets or raw error blobs).
- Keep `SCOUT_DRIVER=database` for zero external search infrastructure in local tests and zip submission.

## 5. Testing Conventions (PHPUnit 12)
- Use `RefreshDatabase` in feature tests and deterministic fixtures in `tests/Fixtures/`.
- Test boundary values explicitly (`likes = 0`, `likes = 99999`, `likes = 100000`, `likes = 100001`, negative, string, missing).
- Run `php artisan test` and `./vendor/bin/pint --test` after changes.

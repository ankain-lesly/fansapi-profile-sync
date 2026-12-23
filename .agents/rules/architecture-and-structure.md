---
description: Enforces Pragmatic Action-Driven Laravel 13 directory boundaries, contracts, and strict anti-clutter rules.
---

# Architecture & File Structure Rule

## 1. Approved Architecture: Pragmatic Action-Driven Laravel 13
All application code under `app/` MUST fit cleanly into these directories:

- `app/Actions/` — Single-responsibility use cases (e.g., `SyncProfileAction`, `LegacyBrokenSyncProfileAction`, `ScheduleProfileRefreshAction`, `RunWorkloadAction`). Every Action exposes one clear `execute(...)` method.
- `app/Clients/` — Upstream source contracts (`ProfileSource`) and implementations (low-RAM live HTTP fetcher + deterministic local fixture source).
- `app/Console/Commands/` — Thin CLI entry points for syncing profiles, triggering repeatable workloads, and scheduling refreshes. No business logic inside commands.
- `app/Data/` — Immutable PHP 8.3 `readonly` DTOs and strict response payload normalizers/validators.
- `app/Jobs/` — Thin queued jobs and queue middleware (error classification, jittered backoff, timeouts, per-account rate-limit/concurrency isolation). Jobs delegate business logic to Actions.
- `app/Models/` — Eloquent models (`Account`, `Profile` with Laravel Scout `Searchable`), casts, and lightweight query scopes only.

## 2. Hard Anti-Clutter Bans (YAGNI)
Do NOT create:
- Unused HTTP controllers, API resources, Blade dashboards, or frontend assets unless explicitly required by a phase deliverable.
- Repository interfaces wrapping Eloquent models.
- Event/Listener or Observer chains where a direct Action call is clearer.
- Helper/Utils grab-bag files or speculative abstractions not tied to a requirement in `docs/plan.md`.
- Extra Composer or npm packages beyond what is required (`laravel/horizon`, `laravel/scout`, `predis/predis` if `phpredis` is absent).

## 3. Incident Reproduction Isolation
- Keep the broken legacy handler isolated in its own Action (`LegacyBrokenSyncProfileAction`) and selectable via an explicit `--mode=legacy|fixed` option so the failure can be reproduced on demand during the live review without contaminating the fixed code path.

## 4. Infrastructure Defaults
- **Database:** SQLite (Laravel 13 default) with strict foreign keys and unique constraints.
- **Search:** Laravel Scout with the `database` driver.
- **Queues, Locks & Rate Limiting:** Redis + Laravel Horizon.

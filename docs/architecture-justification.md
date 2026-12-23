# Architecture Review & Justification

## 1. Architecture Selected: Pragmatic Action-Driven Laravel 13

This service intentionally sits in the middle ground between a **single fat Job** (minimal file count, high coupling) and **heavy layered DDD/Repository architecture** (high ceremony, slow to navigate).

```text
app/
├── Actions/              # Single-purpose use cases (Sync, LegacyBrokenSync, ScheduleRefresh, SummarizeWorkload)
├── Clients/              # ProfileSource contract + Low-RAM HTTP client + LocalFixtureProfileSource
├── Console/Commands/     # Thin CLI entry points (fetch, schedule-refreshes, workload)
├── Data/                 # Readonly DTOs & strict pre-write payload validator
├── Jobs/                 # Thin RefreshProfileJob + IsolateAccountRateLimits middleware
└── Models/               # Account, Profile (Scout Searchable), SyncAttempt
```

**Hard anti-clutter boundaries:** Zero controllers, zero views/dashboards, zero repository wrappers over Eloquent, zero event/observer chains, and zero speculative Composer packages beyond `laravel/horizon`, `laravel/scout`, and `predis/predis`.

---

## 2. Could This Have Been Built Simpler? (Trade-Off Analysis)

Yes—a bare-minimum solution could fit into ~6–8 PHP files (1 Model, 1 fat Job, 1 HTTP Client, 1 Command). Below is every component that *could* have been collapsed, the exact trade-off, and why we chose to keep it.

| Component | Simpler Alternative | Trade-Off of Simpler Version | Why We Chose This Design |
| --- | --- | --- | --- |
| `sync_attempts` table + `SummarizeWorkloadAction` | Parse structured logs or read ephemeral Horizon Redis counters. | Log parsing is brittle; Horizon trims Redis metrics and counts *completed jobs* rather than *valid refreshes*. | Guarantees exact, SQL-verifiable Before (`legacy`) vs. After (`fixed`) metrics (`fansapi:workload --compare`) on demand. |
| `ProfileSource` interface + `LocalFixtureProfileSource` | Use `OnlyFansHttpProfileSource` everywhere and mock with `Http::fake()` in tests. | `Http::fake()` only works inside PHPUnit—it cannot feed live Redis + Horizon worker processes without running an external mock HTTP server. | Lets real Horizon workers execute deterministic local fixtures (`tests/Fixtures/upstream/*.json`) and swap cleanly to live HTTP (`--source=http`) with zero `if/else` branching inside jobs. |
| `ProfilePayloadNormalizer` + `NormalizedProfilePayload` + `InvalidProfilePayloadException` | Inline validation `if` statements directly inside `SyncProfileAction` or `RefreshProfileJob`. | Couples HTTP/JSON schema validation with DB transactions and retry logic, making edge cases harder to audit. | Creates one pure, side-effect-free validation boundary that runs **before** any DB mutation—directly reinforcing the 70% data-protection rubric. |
| Separate CLI commands (`fansapi:fetch`, `fansapi:schedule-refreshes`, `fansapi:workload`) | Merge into a single multi-flag CLI command. | Clutters one command signature with 10+ overlapping options. | Three ~40-line thin commands are self-documenting and faster to demonstrate during a live walkthrough. |

---

## 3. What Cannot Be Simplified Without Weakening Requirements

- **Isolated `LegacyBrokenSyncProfileAction` vs. `SyncProfileAction`:** Required to reproduce the exact upstream corruption (`likes: 120000 -> 0` on `profile.likes: 121000`, `429`, `500`) alongside the fix and run identical Before/After workloads.
- **Database invariants on `profiles`:** `unique(['account_id', 'handle'])`, monotonic `revision` conditional update, separated `last_attempted_at` / `last_succeeded_at` / `last_failed_at` / `last_error_*`, and atomic `refresh_queued_at` pending claim.
- **Queue resilience & isolation:** `IsolateAccountRateLimits` middleware (per-account cooldown + concurrency slot cap), `WithoutOverlapping(expireAfter: 45)`, differentiated `429`/`5xx`/`4xx` retries, and `job 30s < worker 45s < Redis retry_after 90s` alignment.
- **Static local fixtures (`tests/Fixtures/upstream/*.json`):** Explicitly required in the submission package and essential for deterministic offline testing.

---

## 4. Key Advantages of This Decision

1. **Direct 1-to-1 Rubric Traceability:** Every evaluation area maps cleanly to a small, focused file (~40–150 lines) instead of a 300+ line monolithic Job.
2. **Low-RAM & Fast Tests:** Streaming HTTP reads capped at 256 KB, zero headless browser overhead, and a full 26-test (221-assertion) regression suite running in `< 1s`.
3. **Zero-Friction Portability:** SQLite + Scout `database` driver + Predis (`REDIS_CLIENT=predis`) means the submission zip runs anywhere with PHP 8.3 and Redis—no native `phpredis` build or external search server required.
4. **Clear Evolution Path:** When scaling toward 50M jobs/day (see [docs/scaling-50m-analysis.md](./scaling-50m-analysis.md)), swapping SQLite → PostgreSQL or moving `sync_attempts` off the hot write path touches only isolated boundaries without rewriting core domain logic.

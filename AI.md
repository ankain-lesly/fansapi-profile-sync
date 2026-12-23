# AI.md — AI Usage, Verification & Audit Log

This document tracks AI tools used during the FansAPI Laravel 13 profile-sync task, what was independently verified, any incorrect AI suggestions caught, and what remains unverified.

---

## 1. Tools Used
- **Cursor AI Editor**: Custom file editor, codebase browsing and configuration setup
- **Antigravity Code Agent**: Task specification analysis, architecture/governance setup (`AGENTS.md`, `.agents/rules/`, `.agents/skills/`, `docs/plan.md`), and phased implementation support.

---

## 2. What Was Checked & Verified
- Extracted the full task specification directly from `https://fansapi.notion.site/test-task-for-engineer-onyfansapi` and cross-checked every requirement, boundary condition (`likes = 0`, exact `100,000` → 72h, `revision` monotonicity, `429` without `Retry-After`, `500` empty body), and submission deliverable.
- **Phase 0 verified:**
  - Installed local `redis-server` (`redis-cli ping` → `PONG`), `laravel/horizon ^5.52`, `laravel/scout ^11.11`, and `predis/predis ^3.8` (`REDIS_CLIENT=predis`).
  - Configured SQLite + Scout (`database` driver) + Redis/Horizon with aligned timeouts (`job $timeout = 30s < Horizon supervisor timeout = 45s < Redis retry_after = 90s`).
  - Ran `php artisan migrate --force` cleanly for `accounts`, `profiles` (unique `(account_id, handle)`), and `sync_attempts`.
  - Verified end-to-end Redis + Horizon execution: dispatched `php artisan fansapi:workload --count=1`, ran `php artisan horizon`, confirmed `SyncAttempt` persisted (`status=succeeded, http_status=200, attempt_number=1`).
  - Verified `php artisan test` (`6 passed, 28 assertions`) and `./vendor/bin/pint --test` (`PASS`, 41 files).
- **Phase 1 verified ("Before" Baseline):**
  - Implemented `LegacyBrokenSyncProfileAction` and `SummarizeWorkloadAction`, wired `RefreshProfileJob` (`--mode=legacy`) and `fansapi:workload --scenario=incident --report`.
  - Verified `Phase1IncidentReproductionTest` (`php artisan test`: `9 passed, 51 assertions`; `./vendor/bin/pint --test`: `PASS`, 44 files) proving `new_format_valid` (`profile.likes: 121000`, `revision: 11`), `http_429_no_retry_after`, and `http_500_empty_body` all corrupt stored `likes: 120000` to `0` while falsely setting `last_succeeded_at`.
  - Ran live 2-account incident workload on Redis + Horizon (`12` burst jobs for `account-burst` + `4` valid jobs for `account-healthy`):
    - Total attempts: `16` | Claimed successes (completed jobs): `16` | Valid HTTP 200 refreshes: `5` | Attempts/valid refresh: `3.2` | Oldest waiting job age: `4000 ms` (both accounts delayed).
    - Stored DB state: `account-burst/madison420ivy` corrupted to `likes = 0, revision = 11, last_failed_at = null` despite workers reporting 16/16 completed jobs.
- **Phase 2 verified (Profile Retrieval & Data Protection — 70% Weight):**
  - Implemented `config/fansapi.php`, streaming byte-capped `OnlyFansHttpProfileSource`, `ProfilePayloadNormalizer`, `NormalizedProfilePayload`, `InvalidProfilePayloadException`, `SyncProfileAction`, `ScheduleProfileRefreshAction`, `FetchProfileCommand`, and `ScheduleProfileRefreshesCommand`.
  - Verified `Phase2DataProtectionTest` covering all 14 rows of the Phase 2 Test Matrix (`php artisan test`: `18 passed, 145 assertions` in `0.74s`; `./vendor/bin/pint --test`: `PASS`, 54 files).
  - Verified `php artisan fansapi:fetch madison420ivy --source=fixture --fixture=new_format_valid` (`likes = 121000, revision = 11, next_refresh_at = +24h, Peak RAM = 30 MB`) and live `php artisan fansapi:fetch madison420ivy --source=http` (returned `HTTP 400` without OnlyFans signed headers, safely preserved stored `likes = 121000, revision = 11`, `Peak RAM = 34 MB`).
- **Phase 3 verified (Queue Recovery, Retries & Account Isolation — 15% Weight):**
  - Implemented `IsolateAccountRateLimits` middleware (per-account 429 cooldown + concurrency slot cap), `WithoutOverlapping` (`expireAfter=45s`), and differentiated retry policies in `RefreshProfileJob` (`429` jittered backoff + cap, `5xx`/timeout bounded backoff + cap, permanent `4xx`/malformed fail-fast).
  - Verified `Phase3QueueResilienceTest` covering all 6 Phase 3 Test Matrix rows (`php artisan test`: `24 passed, 195 assertions` in `0.88s`; `./vendor/bin/pint --test`: `PASS`, 56 files).
  - Ran live Redis + Horizon "After" 2-account workload (`fansapi:workload --scenario=incident --mode=fixed --fresh` → Horizon → `--report`):
    - Total attempts: `7` | Claimed successes: `5` | Valid HTTP 200 refreshes: `5` (zero false successes) | Retried: `2` | Attempts/valid refresh: `1.4` (down from `3.2` in legacy).
    - Isolation: All 4 `account-healthy` profiles completed within `~1s` of Horizon starting (`12:58:20–12:58:21`) while `account-burst` remained isolated in cooldown/retry through `12:58:24`.
    - Stored DB state: `account-burst/madison420ivy` updated cleanly to `likes = 121000, revision = 11` and preserved across `429`/`500` attempts.
  - Worker crash-replay test verified DB-level idempotency when the same job (and an older revision) is replayed after a DB write before Redis ACK.
- **Phase 4 verified (Observability & 50M Jobs/Day Scaling Analysis — 15% Weight):**
  - Aligned `IsolateAccountRateLimits` log keys (`account`, `profile`, `job_id`, `attempt`, `delay_seconds`), added `fansapi:workload --compare`, and authored `docs/scaling-50m-analysis.md`.
  - Verified `Phase4ObservabilityTest` (`php artisan test`: `26 passed, 221 assertions` in `1.00s`; `./vendor/bin/pint --test`: `PASS`, 57 files) proving full failure → cooldown → recovery log correlation and zero leakage of configured secrets (`app_token`, `sign`, `x_bc`, `Set-Cookie`).
  - Ran warm-Horizon apples-to-apples Before (`legacy`) vs. After (`fixed`) comparison on the exact same 16-job 2-account workload (`fansapi:workload --compare`):
    - False successes: `11` (`legacy`) → `0` (`fixed`)
    - Attempts / Valid Refresh: `3.2` (`legacy`) → `1.5` (`fixed`)
    - Healthy-account oldest waiting job age: `2000 ms` (`legacy`) → `1000 ms` (`fixed`)
    - Stored DB state: `account-burst/madison420ivy` preserved at `likes = 120000, revision = 10` (vs. corrupted to `0` in `legacy`), with `last_succeeded_at` distinguishable from `last_failed_at`.
- **Phase 5 verified (Submission Package & Review Preparation):**
  - Wrote production `README.md` with setup instructions, incident reproduction, fix summary, Before/After warm-Horizon results, crash-replay scope, 50M/day summary, 15-minute production incident plan (triage, rollout, rollback, recovery verification), remaining limits, and time spent.
  - Added [docs/architecture-justification.md](./docs/architecture-justification.md) documenting the Pragmatic Action-Driven Laravel 13 architecture review, simplification trade-offs, advantages, and rationale.
  - Verified full test suite (`php artisan test`: `26 passed, 221 assertions`) and style check (`./vendor/bin/pint --test`: `PASS`, 57 files).
  - Packaged clean submission archive `Ankain_Lesly.zip` (excluding `vendor/`, `.env`, `database.sqlite`, `dump.rdb`, logs, and `.git/`) and uploaded it to Google Drive.

---

## 3. Incorrect AI Suggestions Caught & Corrected
- *Initial doc structure:* First generated a standalone `docs/requirements-and-deliverables.md` and proposed a separate checklist file; corrected after review to use a single `docs/plan.md` acting as both phased plan and checklist, free of schema/code/architecture details.
- *Composer dependency lock under PHP 8.3.6:* Initial `composer require` failed because locked `nunomaduro/collision` resolved `symfony/console v8.2.2` (requiring PHP >= 8.4.1); re-ran with `-W` so Composer resolved PHP 8.3-compatible Symfony packages cleanly.
- *Redis `dump.rdb` artifact:* `redis-server` initially wrote `dump.rdb` into the repo root; added `dump.rdb` to `.gitignore` and removed it from git history.
- *Phase 2 test subtleties caught by PHPUnit:* (1) Using `null`/`true` as PHP associative array keys coerced `true` to `1` and collided `null` with `''`—replaced with explicit tuple lists; (2) `Http::fake([url => Http::response(...)])` reuses a single PSR-7 stream instance after `$stream->close()`—wrapped in a closure `static fn () => Http::response(...)`.
- *Phase 3 healthy-account self-overlap:* Initially dispatched 4 incident jobs to the exact same `healthy_creator` profile, causing `WithoutOverlapping(releaseAfter=2)` to artificially delay the healthy account by `10s`; updated the incident workload to use 4 distinct healthy profiles (`healthy_creator_1..4`), revealing true isolation (`~1s` completion after Horizon start).

---

## 4. What Has Not Been Verified Yet
- Authenticated live `onlyfans.com/api2/v2/users/madison420ivy` HTTP 200 fetch (live endpoint returns `HTTP 400` without signed OnlyFans `app-token`/`sign`/`time`/`x-bc` headers; live HTTP error preservation and `Http::fake()` full OnlyFans JSON parsing are both verified).
- Real OS-level worker crash (`SIGKILL` mid-DB-commit, Redis failover/AOF loss, or distributed lock expiry races under clock skew): the local crash-replay test proves DB idempotency and safe at-least-once delivery, not kernel/Redis crash semantics.
- Real-world 50M jobs/day production load (local workload is a small deterministic test only; scaling limits are analytical and will be documented in Phase 4).

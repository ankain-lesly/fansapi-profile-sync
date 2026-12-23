# AI.md — AI Usage, Verification & Audit Log

This document tracks AI tools used during the FansAPI Laravel 13 profile-sync task, what was independently verified, any incorrect AI suggestions caught, and what remains unverified.

---

## 1. Tools Used
- **Antigravity coding assistant**: Task specification analysis, architecture/governance setup (`AGENTS.md`, `.agents/rules/`, `.agents/skills/`, `docs/plan.md`), and phased implementation support.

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

---

## 3. Incorrect AI Suggestions Caught & Corrected
- *Initial doc structure:* First generated a standalone `docs/requirements-and-deliverables.md` and proposed a separate checklist file; corrected after review to use a single `docs/plan.md` acting as both phased plan and checklist, free of schema/code/architecture details.
- *Composer dependency lock under PHP 8.3.6:* Initial `composer require` failed because locked `nunomaduro/collision` resolved `symfony/console v8.2.2` (requiring PHP >= 8.4.1); re-ran with `-W` so Composer resolved PHP 8.3-compatible Symfony packages cleanly.
- *Redis `dump.rdb` artifact:* `redis-server` initially wrote `dump.rdb` into the repo root; added `dump.rdb` to `.gitignore` and removed it from git history.
- *Phase 2 test subtleties caught by PHPUnit:* (1) Using `null`/`true` as PHP associative array keys coerced `true` to `1` and collided `null` with `''`—replaced with explicit tuple lists; (2) `Http::fake([url => Http::response(...)])` reuses a single PSR-7 stream instance after `$stream->close()`—wrapped in a closure `static fn () => Http::response(...)`.

---

## 4. What Has Not Been Verified Yet
- Authenticated live `onlyfans.com/api2/v2/users/madison420ivy` HTTP 200 fetch (live endpoint returns `HTTP 400` without signed OnlyFans `app-token`/`sign`/`time`/`x-bc` headers; live HTTP error preservation and `Http::fake()` full OnlyFans JSON parsing are both verified).
- Differentiated 429/5xx/4xx retry policies, 2-account noisy-neighbor isolation under Horizon, and worker crash replay tests (planned for Phase 3).
- Real-world 50M jobs/day production load (local workload is a small deterministic test only; scaling limits are analytical).

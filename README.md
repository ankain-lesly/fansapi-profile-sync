# FansAPI Profile Sync — Laravel 13

A lean, production-minded **Laravel 13** OnlyFans profile-sync service (Redis + Horizon + Laravel Scout) that reproduces an upstream API incident, protects valid stored profile data, isolates rate-limited accounts on Horizon queues, and verifies recovery with repeatable tests and metrics.

- **Architecture Review & Justification:** [docs/architecture-justification.md](./docs/architecture-justification.md)
- **50M Jobs/Day Scaling Analysis:** [docs/scaling-50m-analysis.md](./docs/scaling-50m-analysis.md)
- **Phased Plan & Checklist:** [docs/plan.md](./docs/plan.md)

---

## 1. Quick Setup & Local Run

### Prerequisites
- PHP 8.3+ (`ext-pcntl`, `ext-posix`, `ext-pdo_sqlite`, `ext-curl`, `ext-mbstring`)
- Composer 2.x
- Redis server (`127.0.0.1:6379`)

### Setup
```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --force
```

`.env.example` defaults to:
- `DB_CONNECTION=sqlite`
- `QUEUE_CONNECTION=redis` / `CACHE_STORE=redis` / `REDIS_CLIENT=predis`
- `REDIS_QUEUE_RETRY_AFTER=90`
- `SCOUT_DRIVER=database`

### Verify Tests & Code Style
```bash
php artisan test
./vendor/bin/pint --test
```

### Key CLI Commands
```bash
# 1. Start Horizon worker supervisor (timeout=45s, maxProcesses=4 on local)
php artisan horizon

# 2. Fetch a single profile (live streaming HTTP or local fixture) with RAM reporting
php artisan fansapi:fetch madison420ivy --source=fixture --fixture=new_format_valid
php artisan fansapi:fetch madison420ivy --source=http

# 3. Enqueue due profiles (24h > 100k likes, 72h <= 100k likes) with pending deduplication
php artisan fansapi:schedule-refreshes

# 4. Run repeatable 2-account incident workload (Before vs After) and compare
php artisan fansapi:workload --scenario=incident --mode=legacy --fresh
php artisan fansapi:workload --scenario=incident --mode=fixed --fresh
php artisan fansapi:workload --compare
```

---

## 2. The Incident & Reproduction Evidence

### Root Cause
With no recent application deployment, upstream changed response payloads from top-level `likes` (`{"likes": 120000, "revision": 10}`) to nested `profile.likes` (`{"profile": {"likes": 121000}, "revision": 11}`), while intermittently returning `HTTP 429` (no `Retry-After`) and `HTTP 500` (empty body).

The broken legacy handler (`app/Actions/LegacyBrokenSyncProfileAction.php`):
1. Read `likes` only from the top-level JSON key and defaulted missing/error values to `0`.
2. Overwrote valid stored profile data unconditionally and marked every response as a successful refresh (`last_succeeded_at` updated, `last_failed_at = null`).
3. Treated completed queue jobs as proof of successful refreshes while letting one rate-limited account (`account-burst`) stall shared workers and delay healthy accounts (`account-healthy`).

### Reproduce On Demand (Live Review)
```bash
# Automated failing-behavior reproduction tests:
php artisan test --filter=Phase1IncidentReproductionTest

# Live Redis/Horizon 2-account reproduction:
php artisan fansapi:workload --scenario=incident --mode=legacy --fresh
php artisan fansapi:workload --mode=legacy --report
```

---

## 3. Summary of the Fix

### Data Retrieval & Protection (70%)
- **Low-RAM HTTP retrieval (`app/Clients/OnlyFansHttpProfileSource.php`):** Uses Laravel's HTTP/Guzzle streaming (`stream => true`) with a strict **256 KB body cap** (`413` on overflow), immediate stream close, sensitive header scrubbing (`Set-Cookie`, `Authorization`, `app-token`, `sign`, `x-bc`), and configurable upstream headers (`config/fansapi.php`)—no headless browser overhead.
- **Strict pre-write validation (`app/Data/ProfilePayloadNormalizer.php`):** Accepts both top-level `likes` and nested `profile.likes`. Explicit numeric `0` is **valid**; missing, `null`, negative, non-numeric, boolean, `429`, `500`, and malformed payloads are **rejected before any DB write**, preserving the last valid profile intact.
- **Idempotency & monotonic revisions (`app/Actions/SyncProfileAction.php`):** Unique `(account_id, handle)` DB constraint + transactional conditional update (`revision IS NULL OR revision <= incoming_revision`) prevents duplicate profiles and stops older revisions (`rev 10`) arriving late from overwriting newer accepted data (`rev 11`).
- **Distinct audit state & Scout search:** Keeps `last_attempted_at`, `last_succeeded_at`, `last_failed_at`, `last_error_code`, and `last_error_message` strictly separate and re-indexes `Profile` via Laravel Scout (`database` driver).
- **24h / 72h cadence & deduplication (`app/Actions/ScheduleProfileRefreshAction.php`):** `likes > 100,000` schedules `+24h`; `likes <= 100,000` (including exact `100,000`) schedules `+72h`. Atomic `refresh_queued_at` claiming prevents duplicate pending jobs.

### Queue Recovery, Retries & Isolation (15%)
- **Differentiated failure handling (`app/Jobs/RefreshProfileJob.php`):**
  - `HTTP 429` (no `Retry-After`): sets per-account cooldown in Redis and releases with **randomized jitter** (`base + random_int(min, max)`) up to `max_429_retries = 3`.
  - Timeouts (`504`) & `HTTP 5xx`: bounded exponential backoff + jitter up to `max_transient_retries = 3`.
  - Permanent `4xx` / malformed payloads: fail fast with **zero retries**, preserving valid data.
- **Timeout alignment & duplicate-attempt prevention:**
  - Enforced strict inequality: **job `$timeout` (`30s`) < Horizon supervisor `timeout` (`45s`) < Redis `retry_after` (`90s`)** (locked by `Phase0BaselineTest`).
  - Combined with `WithoutOverlapping("profile:{$profileId}")->releaseAfter(2)->expireAfter(45)` and DB-level `revision` monotonicity so two workers cannot process the same long-running attempt concurrently.
- **Noisy-neighbor isolation (`app/Jobs/Middleware/IsolateAccountRateLimits.php`):** Per-account `429` cooldown + atomic concurrency slot cap releases bursting account jobs in `<1ms` without holding Horizon workers, keeping healthy accounts moving and allowing clean recovery once cooldown clears.

---

## 4. Before vs. After Workload Results

**Workload parameters (`fansapi:workload --scenario=incident`):**
- `account-burst` (`madison420ivy`, starting `likes=120,000, rev=10`): **12 jobs** (10× `http_429_no_retry_after`, 1× `new_format_valid`, 1× `http_500_empty_body`; legacy `429` stall = `400ms`, fixed cooldown = `2s`, jitter = `1–3s`).
- `account-healthy` (`healthy_creator_1..4`, starting `likes=120,000, rev=10`): **4 jobs** (`old_format_valid`) queued behind the burst.
- Executed back-to-back against a warm Redis + Horizon supervisor (`maxProcesses=4`).

| Metric | Before (`legacy`) | After (`fixed`) |
| --- | :---: | :---: |
| Total Attempts | 16 | 6 |
| Claimed Successes (Completed Jobs) | 16 | 4 |
| Valid Refreshes (HTTP 200) | 5 | 4 |
| **False Successes (Claimed − Valid)** | **11** | **0** |
| Retried Attempts | 0 | 2 |
| **Attempts / Valid Refresh** | **3.2** | **1.5** |
| **Oldest Waiting Job Age — Healthy Account** | **2000 ms** | **1000 ms** |
| `account-burst/madison420ivy` Stored Likes | **0** *(corrupted)* | **120,000** *(preserved; `121,000` on rev 11 recovery)* |

---

## 5. Worker Crash Replay Verification

`Phase3QueueResilienceTest::test_worker_crash_replay_after_database_write_is_idempotent` executes a valid DB write (`likes = 121000, revision = 11`) and immediately replays both the identical job payload and a stale `revision = 10` payload (simulating a worker dying before Redis ACK).

- **What this local test proves:** At-least-once redelivery is safe at the application/DB layer—no duplicate profile rows, no regression from stale revisions, and idempotent final state.
- **What it does NOT prove:** Kernel-level `SIGKILL` mid-transaction commit, Redis AOF/RDB failover loss, or distributed lock expiry races under multi-node clock skew.

---

## 6. 50M Jobs/Day Scaling Analysis

See [docs/scaling-50m-analysis.md](./docs/scaling-50m-analysis.md) for the full analysis. Key summary:
- **~579 jobs/sec average** hides 3x–10x schedule-alignment bursts, retry amplification during `429`/`5xx` storms, and tail-latency concurrency spikes ($L = \lambda W$).
- **Next metrics to measure:** 10s/1m peak arrivals, job duration p50/p95/p99, active concurrency, retry amplification ratio, DB lock waits & IOPS, Redis CPU/ops/ZSET size, upstream rate-limit ceilings, and top-1% hot accounts.
- **First likely bottleneck:** SQLite single-writer lock contention + synchronous per-attempt `sync_attempts` writes (followed by single-Redis CPU/key contention and upstream egress ceilings).
- **First change:** Migrate to PostgreSQL + PgBouncer, move per-attempt telemetry off the hot OLTP write path into structured logs/metrics pipelines, decouple Scout indexing from synchronous commits, split Redis queues vs. locks/cache, and add cadence jitter (`±10%`).
- *Disclaimer: The 16-job local workload does not prove 50M jobs/day capacity.*

---

## 7. Production Incident Plan

### First 15 Minutes (Triage & Mitigation)
1. **Verify scope & stop data corruption (Min 0–5):**
   - Query recent `profiles` where `likes = 0` updated in the last 30–60 minutes vs. historical baseline; confirm no recent app deploy (`git rev-parse HEAD` / release log).
   - Inspect sample raw upstream responses (with secrets scrubbed) to confirm schema shift (`profile.likes`) and `429`/`500` rates.
   - If the broken handler is actively zeroing valid profiles, **pause Horizon (`php artisan horizon:pause`)** immediately to halt further corruption.
2. **Isolate noisy neighbors & check queue health (Min 5–10):**
   - Check Horizon wait time, oldest waiting job age, `queues:default:delayed` ZSET size, and top accounts by `429` error count.
   - Apply temporary per-account cooldown / rate-limit cap on bursting accounts so healthy accounts are not starved when workers resume.
3. **Prepare targeted fix & backfill list (Min 10–15):**
   - Export affected `profile_id`s whose `likes` dropped to `0` since incident start for post-fix backfill.

### Rollout Plan
1. Deploy dual-format validator, monotonic revision guard, differentiated retries, and `IsolateAccountRateLimits` to a **canary Horizon supervisor** (e.g., 5–10% of traffic or a dedicated cohort).
2. Unpause canary workers and monitor for 10–15 minutes: confirm `valid_refreshes` climb, `likes = 0` regressions drop to `0`, and healthy-account wait time stays flat.
3. Roll out to 100% of supervisors and re-enqueue the affected backfill list with jittered dispatch.

### Rollback Criteria
Immediately pause/roll back if any of the following occur:
- Valid `HTTP 200` payloads are unexpectedly rejected (`missing_likes` / `non_numeric_likes` spike on known-good payloads).
- Worker OOM/crash rate increases or `WithoutOverlapping` lock contention causes healthy-account wait age to climb.
- DB write latency or Redis CPU saturates (>80% sustained) due to retry/release churn.

### Recovery Verification
- `likes = 0` unexpected drops = **0**; backfilled profiles restored to valid likes/revisions.
- `Claimed Successes === Valid Refreshes` (zero false successes).
- `Attempts / Valid Refresh` stabilizes near `1.0–1.2` as upstream `429` clears.
- Oldest waiting job age returns to normal SLA across all accounts.

---

## 8. Remaining Limits & Time Spent

- **Remaining limits:**
  - Unauthenticated live calls to `https://onlyfans.com/api2/v2/users/madison420ivy` return `HTTP 400` without OnlyFans signed headers (`FANSAPI_APP_TOKEN`, `FANSAPI_SIGN`, `FANSAPI_TIME`, `FANSAPI_X_BC`); live HTTP error preservation (`Peak RAM = 34 MB`) and full OnlyFans JSON parsing (`Http::fake()`) are both verified.
  - Local setup uses SQLite + single-node Redis for zero-friction evaluation; production scale requires PostgreSQL + sharded Redis/queues per [docs/scaling-50m-analysis.md](./docs/scaling-50m-analysis.md).
- **Time spent:** ~1.5 hours end-to-end (specification analysis, architecture & governance setup, Phases 0–5 implementation, live Redis/Horizon verification, and documentation).

# FansAPI Profile Sync — Phased Plan & Master Checklist

**Source Specification:** `https://fansapi.notion.site/test-task-for-engineer-onyfansapi`  
**Timebox:** 6–7 hours (target: ~2 hours)  
**Assessment Weights:** Data Retrieval & Protection **70%** | Queue Recovery & Isolation **15%** | Observability, Scaling & Explanation **15%**

> **Plan Hygiene:** This document tracks phases, scope, key issues, checkable deliverables, success criteria, and test matrices only. Each phase is planned independently before implementation per `.agents/rules/phase-planning-protocol.md`.

---

## Phase 0 — Environment, Baseline Setup & Fixtures

**Scope:** Prepare the minimal Laravel 13, Redis, Horizon, and Scout runtime with repeatable local fixtures and a basic workload trigger. No dashboard, search UI, or full API.

**Key Issues Addressed:**
- Unconfigured Redis/Horizon/Scout runtime.
- Need for deterministic local fixtures before reproducing the upstream incident.

**Deliverables:**
- [x] Install and verify Laravel Horizon, Laravel Scout, and Redis connectivity.
- [x] Configure database, Scout search indexing, and Horizon queue runtime.
- [x] Create deterministic local response fixtures covering:
  - [x] Old format (`likes: 120000`, `revision: 10`)
  - [x] New format (`profile.likes: 121000`, `revision: 11`)
  - [x] `HTTP 429` without `Retry-After` header
  - [x] `HTTP 500` with empty body
  - [x] Boundary/malformed payloads (`likes: 0`, missing `likes`, negative `likes`, non-numeric `likes`)
- [x] Provide a repeatable CLI trigger to enqueue and run profile refresh workloads.

**Success Criteria:**
- [x] Application boots cleanly, migrations run, Horizon processes Redis jobs, and baseline test suite passes.

---

## Phase 1 — Incident Reproduction ("Before" Baseline)

**Scope:** Reproduce the reported upstream production incident before implementing any fix and capture baseline evidence.

**Key Issues Addressed:**
- Oldest waiting jobs keep getting older.
- Workers report completed jobs while profiles show stale or zeroed data.
- One busy/rate-limited account delays other accounts.
- Incident occurred with no recent application deployment.

**Deliverables:**
- [x] Implement the broken baseline handler (reads top-level `likes`, defaults missing value to `0`, marks every response as a successful refresh).
- [x] Write and run failing reproduction test(s) demonstrating:
  - [x] New format (`profile.likes: 121000`, `revision: 11`) corrupting valid stored `likes: 120000` to `0`.
  - [x] `HTTP 429` (no `Retry-After`) and `HTTP 500` (empty body) corrupting data or falsely counting as successful refreshes.
- [x] Run the repeatable 2-account workload in broken mode and record baseline metrics:
  - [x] Successful refreshes
  - [x] Attempts per successful refresh
  - [x] Age of oldest waiting job
  - [x] Resulting stored database state

**Success Criteria:**
- [x] Failing reproduction test output and "Before" metrics are captured and verifiable on demand.
- [x] Evidence proves a completed queue job is not proof of a valid profile refresh.

---

## Phase 2 — Profile Retrieval & Data Protection *(70% Weight)*

**Scope:** Deliver working low-RAM profile retrieval (`onlyfans.com/madison420ivy`), dual-format parsing, strict validation, duplicate/ordering protection, audit state separation, and 24h/72h scheduling.

**Key Issues Addressed:**
- Live profile retrieval without excessive RAM usage.
- Upstream response format shift erasing valid profile data.
- Distinguishing valid `0` likes from missing, negative, or non-numeric values.
- Duplicate profiles from concurrent/duplicate jobs.
- Stale out-of-order responses overwriting newer accepted data.
- Conflating attempt timestamps with successful refreshes and failures.
- Repeatedly scheduling already-pending refresh work.

**Deliverables:**
- [x] Working low-RAM full profile retrieval for `onlyfans.com/madison420ivy`.
- [x] Dual-format ingestion accepting both top-level `likes` and nested `profile.likes`.
- [x] Pre-write validation rejecting missing, negative, and non-numeric `likes`, while accepting explicit numeric `0`.
- [x] Failed requests and malformed responses leave last valid profile intact and do not count as successful refreshes.
- [x] Duplicate/concurrent job protection preventing duplicate profile records.
- [x] Monotonic `revision` guard preventing an older revision arriving late from overwriting newer accepted data.
- [x] Separate tracking for last attempt, last successful refresh, and failure details.
- [x] Refresh cadence scheduling: `> 100,000` likes every **24 hours**; `<= 100,000` likes (including exact `100,000`) every **72 hours**.
- [x] Pending-work deduplication preventing repeated scheduling of already-queued profiles.
- [x] Focused regression test suite covering every case in the Phase 2 Test Matrix, run with recorded passing results.

**Phase 2 Test Matrix:**

| Case | Input / Scenario | Expected Result | Checked |
| --- | --- | --- | :---: |
| Live retrieval | Fetch `onlyfans.com/madison420ivy` | Full profile retrieved within low RAM budget | [x] |
| Old format valid | `likes: 120000`, `revision: 10` | Stored `likes = 120000`, `revision = 10`, success recorded | [x] |
| New format valid | `profile.likes: 121000`, `revision: 11` | Updated to `likes = 121000`, `revision = 11`, success recorded | [x] |
| Explicit zero | `likes: 0` (or `profile.likes: 0`) | Accepted as valid `0` | [x] |
| Missing `likes` | Field absent or `null` | Rejected; last valid data preserved; failure recorded | [x] |
| Negative `likes` | `likes: -5` | Rejected; last valid data preserved; failure recorded | [x] |
| Non-numeric `likes` | `likes: "120k"` or `""` | Rejected; last valid data preserved; failure recorded | [x] |
| HTTP 429 / 500 empty | Rate limit or empty 500 body | Last valid data preserved; not counted as success | [x] |
| Duplicate execution | Concurrent/repeated jobs for same profile | Single profile record; no duplicates | [x] |
| Out-of-order revision | `revision: 10` arrives after `revision: 11` | `revision: 11` data (`121000`) preserved | [x] |
| Cadence boundary `> 100k` | `likes = 100001` | Scheduled for 24-hour refresh | [x] |
| Cadence boundary `= 100k` | `likes = 100000` | Scheduled for 72-hour refresh | [x] |
| Cadence boundary `< 100k` | `likes = 99999` | Scheduled for 72-hour refresh | [x] |
| Pending deduplication | Scheduler runs while refresh is already pending | No duplicate job enqueued | [x] |

---

## Phase 3 — Queue Recovery, Retries & Account Isolation *(15% Weight)*

**Scope:** Differentiated failure handling, timeout configuration, 2-account noisy-neighbor isolation, recovery verification, and worker crash replay testing.

**Key Issues Addressed:**
- Retry storms and unbounded retries on `429` without `Retry-After`.
- Two workers processing the same long-running attempt due to misaligned timeouts.
- One rate-limited account consuming all worker capacity and delaying healthy accounts.
- Worker dying after a database write and before acknowledging the job.

**Deliverables:**
- [x] Differentiated handling with retry limits for:
  - [x] `HTTP 429` without `Retry-After` (randomized jitter backoff + retry cap)
  - [x] Timeouts and temporary `5xx` errors (bounded backoff + retry cap)
  - [x] Permanent `4xx` / malformed failures (fail fast, no blind retries)
- [x] Configured and documented relationship between worker timeout, job timeout, and Redis `retry_after`, plus duplicate-processing prevention for long-running attempts.
- [x] Repeatable 2-account workload with small, recorded job counts and delays:
  - [x] Account A bursts into `429` rate limits.
  - [x] Account B continuously receives valid responses.
- [x] Proof of isolation: Account B continues refreshing while Account A is rate-limited, and Account A recovers when the rate limit clears.
- [x] Worker crash-replay test: replay a job after its database write and document what the local test proves vs. does not prove about a real worker crash.

**Phase 3 Test Matrix:**

| Case | Scenario | Expected Result | Checked |
| --- | --- | --- | :---: |
| 429 randomized backoff | `429` without `Retry-After` | Retried with randomized delay; stops at retry cap | [x] |
| 5xx / timeout handling | `500` empty body or timeout | Bounded retries; valid data untouched | [x] |
| Permanent failure | Malformed / permanent `4xx` | Fails without exhausting retry loop; valid data untouched | [x] |
| Account isolation | Account A bursts `429`; Account B healthy | Account B completes refreshes without starvation | [x] |
| Rate-limit recovery | Account A `429` clears | Account A resumes and completes valid refreshes | [x] |
| Crash replay | Replay job after DB write before ACK | Idempotent DB state; no duplicate/corrupted data | [x] |

---

## Phase 4 — Observability & 50M Jobs/Day Scaling Analysis *(15% Weight)*

**Scope:** Secret-free correlated logging, before-and-after workload comparison, and analytical capacity/bottleneck assessment at 50M jobs/day (~579 jobs/sec average).

**Key Issues Addressed:**
- Lack of end-to-end visibility across accounts, profiles, jobs, and attempts.
- Risk of leaking secrets into logs.
- Misleading average throughput (~579 jobs/sec) hiding peak load and bottlenecks.

**Deliverables:**
- [x] Secret-free structured logs tracing `account`, `profile`, `job`, and `attempt` through failure and recovery.
- [x] Same-workload Before vs. After metrics report:
  - [x] Successful refreshes
  - [x] Attempts per successful refresh
  - [x] Age of oldest waiting job
  - [x] Stored database state verification
- [x] 50M jobs/day scaling analysis covering:
  - [x] Why ~579 jobs/sec average does not capture peak load or required capacity
  - [x] Next metrics to measure (peak arrivals, job duration, concurrent work, retry amplification, DB & Redis pressure, upstream limits, largest accounts)
  - [x] First likely bottleneck in this solution, evidence to collect, and first change to make
  - [x] Explicit disclaimer that the local workload does not prove 50M jobs/day capacity

**Success Criteria:**
- [x] Logs cleanly trace a full failure-to-recovery lifecycle with zero secrets exposed.
- [x] Before/After comparison shows measurable recovery in success rate, retry efficiency, oldest waiting job age, and DB integrity.

---

## Phase 5 — Submission Package & Review Preparation

**Scope:** Final documentation, clean archive packaging, and readiness for the 30-minute technical review call.

**Deliverables:**
- [x] `README.md` containing:
  - [x] Setup instructions (including Redis, Horizon, Scout, migrations, tests, and workload command)
  - [x] Failure explanation, reproduction evidence, fix summary, before/after results, remaining limits, and time spent
  - [x] Production incident plan: first 15 minutes (checks & mitigation), rollout plan, rollback criteria, and recovery verification
- [x] `AI.md` finalized with tools used, what was verified, any incorrect suggestions caught, and what remains unverified.
- [x] Full test suite (`php artisan test`) and code formatting check (`./vendor/bin/pint --test`) passing cleanly.
- [x] `Firstname_Lastname.zip` packaged with source, dependency lockfiles, setup instructions, local response fixtures, regression tests, `README.md`, and `AI.md`.
- [x] Ready for 30-minute call: live reproduction of one failure + walkthrough of the fix.

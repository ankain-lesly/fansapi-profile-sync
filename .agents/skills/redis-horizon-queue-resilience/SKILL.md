---
name: redis-horizon-queue-resilience
description: >-
  Use this skill when configuring Redis, Laravel Horizon supervisors, queue
  timeouts, retry_after alignment, jittered 429 backoff, per-account rate-limit
  isolation, or worker crash-replay tests in this repository.
---

# Redis & Horizon Queue Resilience Runbook

## 1. Timeout Alignment Invariant
Always maintain the strict inequality:
`job $timeout < Horizon supervisor timeout < config/queue.php redis retry_after`

- **Job `$timeout`** (e.g., `30s`): Max time a single job attempt may run before PHP/worker terminates it.
- **Worker / Horizon supervisor `timeout`** (e.g., `45s`): Must exceed job `$timeout` so the worker can cleanly fail/log the job rather than hard-killing mid-cleanup.
- **Redis `retry_after`** (e.g., `90s`): Must comfortably exceed worker `timeout` so Redis does not re-deliver an in-flight job to a second worker while the first is still running.
- **Duplicate-attempt guard:** Combine `retry_after` sizing with `WithoutOverlapping` (keyed by account/profile with explicit `expireAfter` / `releaseAfter`) and DB-level idempotency (`revision` guard + unique constraints).

## 2. Differentiated Error Handling & Retry Caps
Classify upstream failures explicitly in the job/client layer:
- **HTTP 429 (no `Retry-After`):** Release back to queue with **randomized jitter delay** (e.g., exponential base + random jitter) and enforce a strict max attempts / `retryUntil` cap.
- **Network timeouts & HTTP 5xx (including empty body):** Retry with bounded exponential backoff + jitter up to a small retry cap.
- **Permanent 4xx & malformed payloads:** Fail fast (record failure state on the profile, do **not** retry blindly, do **not** overwrite valid profile data).

## 3. Noisy-Neighbor Account Isolation
Prevent one rate-limited account from starving healthy accounts:
- Apply per-account Redis concurrency/rate-limit middleware (`Redis::throttle` or `Redis::funnel` keyed by `account_id`) and/or circuit-breaker cooldown key in Redis when an account hits `429`.
- Release throttled jobs with jitter without blocking worker slots so other accounts continue processing immediately.
- Track queue wait age (oldest waiting job timestamp) and attempts per successful refresh to prove isolation in before/after workload runs.

## 4. Worker Crash Replay Verification
- Simulate a crash-before-ACK by executing the DB write for a valid refresh and then replaying the exact same job payload (same revision and older revision).
- Verify no duplicate rows, no corrupted counters/timestamps, and idempotent final state.
- Document clearly what the local replay proves (DB idempotency & duplicate-delivery safety) vs. what it does not prove (OS-level `SIGKILL`, Redis failover/persistence loss, mid-transaction crash, or lock expiry race under real distributed load).

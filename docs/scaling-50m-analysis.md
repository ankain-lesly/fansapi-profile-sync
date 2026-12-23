# 50M Jobs/Day Scaling & Bottleneck Analysis

> **Scope Disclaimer:** The local 2-account Horizon workload in this repository (16 jobs) verifies correctness, data protection, retry behavior, and account isolation mechanics only. **It is not proof that this local setup handles 50 million jobs per day.**

---

## 1. Why 579 Jobs/Sec Average Does Not Tell You Required Capacity

50,000,000 jobs/day averages out to **~578.7 jobs/second** ($\frac{50{,}000{,}000}{86{,}400}$). Provisioning for the daily average guarantees queue collapse because real refresh workloads are heavily non-uniform:

- **Schedule Alignment Spikes:** With 24h (`> 100k` likes) and 72h (`<= 100k` likes) cadences, profiles onboarded or backfilled in bulk become due together, producing **3x–10x peak bursts** (~1,700–5,800 jobs/sec) unless jittered across refresh windows.
- **Retry Amplification:** If 20% of upstream traffic hits `HTTP 429` or `5xx` with up to 3 attempts, effective queue ingress multiplies by **1.4x–2.0x** right when upstream latency is already degraded.
- **Concurrency via Little's Law ($L = \lambda \times W$):** At a conservative 3x peak ($\lambda \approx 1{,}750\text{ jobs/s}$) and $W = 0.5\text{s}$ average upstream round-trip, the system needs **$L \approx 875$ concurrent workers**; if upstream tail latency degrades to $W = 2.5\text{s}$, required concurrency jumps to **~4,375 workers** before queue wait age begins climbing unboundedly.

---

## 2. What to Measure Next (Before Scaling)

1. **Peak Arrival Rate:** 10-second and 1-minute p99 enqueue rates vs. daily average, segmented by scheduler waves vs. on-demand triggers.
2. **Job Duration Distribution (p50 / p95 / p99):** Split into upstream HTTP connect/TTFB time, payload parse time, and DB commit time.
3. **Concurrent In-Flight Work:** Active Horizon workers per supervisor, idle worker headroom, and Redis `queues:*:reserved` count.
4. **Retry Amplification Ratio:** `total_attempts / valid_refreshes`, broken down by `429`, `5xx`, timeout, and permanent `4xx`.
5. **Database & Redis Pressure:** DB write IOPS, row-lock wait times, transaction commit latency, Redis CPU utilization (single-threaded command loop), memory footprint, `queues:*:delayed` ZSET cardinality, and network bandwidth.
6. **Upstream Rate Limits:** Per-IP, per-session/token, and per-account `429` thresholds and recovery windows.
7. **Hot / Largest Accounts:** Skew analysis (top 1% accounts by job share and `429` rate) to determine whether one tenant can saturate shared queues or locks.

---

## 3. Likely First Bottleneck, Evidence & First Change

### Likely First Bottleneck in This Solution
**SQLite single-writer database lock contention + synchronous per-attempt `sync_attempts` writes.**
- Every job currently performs at least two DB writes (`profiles` transactional update + `sync_attempts` insert) plus Scout `database` index updates. Under concurrent workers even at a few hundred jobs/sec, SQLite's file-level write lock serializes all writers and fails with `SQLITE_BUSY`.
- **Second bottleneck right behind it:** Single-instance Redis handling Horizon metrics, queue lists, delayed ZSETs, `WithoutOverlapping` locks, and per-account cooldown/slot keys on one CPU core, plus upstream per-IP rate-limit ceilings.

### Evidence to Collect First
- **DB:** Write latency p95/p99, lock wait counts (`SQLITE_BUSY` / PostgreSQL `pg_stat_activity` `Lock` waits), and `profiles` vs. `sync_attempts` write amplification.
- **Redis:** `INFO cpu` (`used_cpu_sys` / `used_cpu_user`), `INFO stats` (`instantaneous_ops_per_sec`), `SLOWLOG GET`, and `ZCARD` on delayed/reserved sets.
- **Queue / Upstream:** Oldest waiting job age per queue, Horizon wait-time snapshots, and `429` percentage by account/proxy pool.

### First Architectural Change to Make
1. **Replace SQLite with PostgreSQL** (using connection pooling like PgBouncer), **move per-attempt telemetry (`sync_attempts`) out of the hot OLTP write path** into structured logs / Prometheus / ClickHouse (keeping only lightweight profile state in Postgres), and **decouple Scout indexing** from synchronous job commits (batch or async indexing).
2. **Next immediate step:** Split Redis roles (dedicated Redis for queues/Horizon vs. locks/cache), shard queues by account tier/hash (isolating top hot accounts onto dedicated Horizon supervisors), and add jitter to `next_refresh_at` (`24h +/- 10%`, `72h +/- 10%`) to flatten schedule-alignment spikes.

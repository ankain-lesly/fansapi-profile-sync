---
name: fansapi-profile-retrieval
description: >-
  Use this skill when implementing or debugging low-RAM OnlyFans profile
  retrieval (e.g. onlyfans.com/madison420ivy), dual-format JSON parsing,
  strict likes/revision validation, or 24h/72h refresh cadence scheduling.
---

# FansAPI Profile Retrieval & Data Protection Guide

## 1. Low-RAM Profile Retrieval (`onlyfans.com/<handle>`)
- Never spawn a headless browser (Playwright/Puppeteer/Chrome) when an HTTP fetch suffices.
- Use Laravel's HTTP client (Guzzle) with:
  - Strict `connectTimeout` and `timeout` budgets.
  - Streaming/capped body reads (enforce a maximum byte cap so unexpectedly large responses cannot spike worker RAM).
  - Targeted extraction of profile metadata/JSON fields, discarding raw response bodies immediately after parsing.
- Route all fetches through the `ProfileSource` contract so live HTTP retrieval and local fixture replay share the exact same validation and persistence pipeline.

## 2. Dual-Format Response Normalization & Validation
Support both upstream formats cleanly:
- **Old format:** `{"likes": 120000, "revision": 10}`
- **New format:** `{"profile": {"likes": 121000}, "revision": 11}`

Strict validation rules (must execute **before** any DB update):
- **Missing `likes`** (absent from both top-level and `profile.likes`, or `null`) → **INVALID**.
- **Explicit numeric `0`** (`0` or integer `0`) → **VALID**.
- **Negative or non-numeric `likes`** (e.g. `-1`, `"abc"`, `""`, `[]`, `true`) → **INVALID**.
- **Malformed JSON, empty HTTP 500 body, or HTTP 429** → **INVALID**; must never erase last valid profile data or increment/mark a successful refresh.

## 3. Revision Ordering
- Treat `revision` as a strictly increasing upstream version per profile.
- Accept an incoming valid payload only when no revision is stored yet or `incoming_revision > stored_revision`.
- When an older revision arrives late (e.g. `revision: 10` after `revision: 11`), record the attempt/staleness in logs without overwriting newer accepted profile data.

## 4. Refresh Cadence & Pending-Work Deduplication
- `likes > 100000` → schedule next refresh in **24 hours**.
- `likes <= 100000` (including exact **`100000`**) → schedule next refresh in **72 hours**.
- Before dispatching a refresh job, check whether a refresh for that profile is already pending/queued (e.g., `refresh_queued_at` marker + atomic lock) so repeated scheduler ticks do not enqueue duplicate work.

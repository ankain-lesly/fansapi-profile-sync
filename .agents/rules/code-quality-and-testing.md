---
description: Enforces PHP 8.3 strict types, data-protection invariants, secret-free logging, formatting, and regression testing.
---

# Code Quality, Logging & Testing Rule

## 1. PHP & Laravel Standards
- Every new PHP file in `app/` and `tests/` MUST begin with `declare(strict_types=1);`.
- Use explicit parameter types, return types, and `readonly` DTOs for parsed upstream payloads.
- Validate all upstream payloads **before** mutating database state. Never silently coerce missing or malformed fields to `0`.

## 2. Data-Protection Invariants
- Never treat a completed queue job as proof of a successful profile refresh.
- Always keep `last_attempted_at`, `last_succeeded_at`, and failure state (`last_failed_at`, error summary) distinct.
- Enforce idempotency and monotonic `revision` guards atomically at the database boundary so concurrent or out-of-order deliveries cannot duplicate rows or regress data.

## 3. Secret-Free Structured Logging
- Log structured context containing `account`, `profile`, `job_id`, `attempt`, and outcome/error classification so every job can be traced across failure and recovery.
- **Never** log secrets, auth headers, cookies, API keys, or sensitive tokens.

## 4. Testing & Formatting Gate
- Every bug reproduction and requirement in `docs/plan.md` must have a focused PHPUnit test in `tests/Unit/` or `tests/Feature/` using deterministic local fixtures in `tests/Fixtures/`.
- Before completing any phase, run:
  - `php artisan test`
  - `./vendor/bin/pint --test` (or format with `./vendor/bin/pint` and re-run tests)

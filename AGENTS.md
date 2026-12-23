# AGENTS.md — FansAPI Profile Sync (Laravel 13)

## Mission
Build a clean, minimal, production-minded **Laravel 13** OnlyFans profile-sync service (Redis + Horizon + Scout) that reproduces an upstream API incident, protects valid stored data, keeps queues resilient under rate-limit bursts, and proves recovery with repeatable tests and metrics.

## Evaluation Priority
- **70%** — Profile retrieval (`onlyfans.com/madison420ivy`, low RAM) & data protection (dual format, strict validation, revision monotonicity, idempotency, 24h/72h cadence).
- **15%** — Queue recovery, differentiated retries, timeout alignment, noisy-neighbor account isolation, and crash-replay verification.
- **15%** — Secret-free observability, before/after workload metrics, 50M jobs/day scaling analysis, 15-min production runbook (`README.md`), and `AI.md`.

## Strict Anti-Clutter Policy
- Keep the codebase small and purposeful. A dashboard, full REST API, and polished UI are **out of scope**.
- Follow **Pragmatic Action-Driven Laravel** (`app/Actions`, `app/Clients`, `app/Console/Commands`, `app/Data`, `app/Jobs`, `app/Models`).
- Never introduce unused controllers, views, repository layers, observers, or speculative packages.

## Mandatory Working Protocol
1. **Plan one phase at a time:** Read [docs/plan.md](./docs/plan.md) and follow `.agents/rules/phase-planning-protocol.md` before writing code for any phase.
2. **Keep `docs/plan.md` clean:** `docs/plan.md` is the single phased plan and checklist. Never add DB schemas, code snippets, architecture diagrams, or design patterns to it.
3. **Load relevant skills before coding:**
   - `.agents/skills/laravel-13-action-patterns/SKILL.md`
   - `.agents/skills/redis-horizon-queue-resilience/SKILL.md`
   - `.agents/skills/fansapi-profile-retrieval/SKILL.md`
4. **Verify before checking off:** Never check `[x]` in `docs/plan.md` until automated tests (`php artisan test`) and/or recorded workload evidence confirm the deliverable.
5. **Maintain `AI.md`:** Log tools used, verified outputs, any caught AI mistakes, and what remains unverified at the end of each phase.
6. **Justify & confirm before commit:** Include a concise justification summary at the end of each phase plan and phase completion report, and **never run `git commit` until the user explicitly confirms**.

## Workspace Rules
- `.agents/rules/architecture-and-structure.md` — Enforces directory boundaries, contracts, and YAGNI discipline.
- `.agents/rules/phase-planning-protocol.md` — Enforces independent per-phase planning and checklist verification.
- `.agents/rules/code-quality-and-testing.md` — Enforces strict typing, validation boundaries, secret-free logging, Pint formatting, and regression tests.

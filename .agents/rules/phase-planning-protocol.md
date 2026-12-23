---
description: Enforces independent per-phase planning and keeps docs/plan.md clean as the single plan-as-checklist document.
---

# Phase Planning & Plan Hygiene Rule

## 1. Single Source of Truth (`docs/plan.md`)
- `docs/plan.md` is **both** the phased plan and the master checklist. Do not create separate checklist files.
- `docs/plan.md` MUST remain **strictly free** of:
  - Database schemas or migration column lists
  - Code snippets or class/method signatures
  - Architecture diagrams or design-pattern explanations
- `docs/plan.md` ONLY tracks: phase scope, key issues, checkable `[ ]` deliverables, success criteria, and test/metric matrices.

## 2. Independent Per-Phase Planning
Before implementing any phase from `docs/plan.md`:
1. Select **one phase** at a time in order (Phase 0 → Phase 5).
2. Draft a focused phase implementation plan detailing only that phase's concrete files, technical design, edge cases, and verification commands.
3. Get user confirmation on the phase plan before modifying application code.
4. Load the relevant `.agents/skills/` before writing code for that phase.

## 3. Verification-Gated Checklist Updates & Phase Commits
- Never mark a `[ ]` item `[x]` in `docs/plan.md` based on assumptions or code inspection alone.
- Every checked item must be backed by a passing PHPUnit test, a verified CLI/Horizon run, or recorded metric output.
- At the end of each phase, update `AI.md` with what was verified, any mistakes caught, and what remains unverified.
- **Mandatory Phase Commit:** Once a phase is tested, verified, checked off in `docs/plan.md`, and logged in `AI.md`, create a clean `git commit` for that phase (e.g. `phase-0: ...`) **before** starting to plan the next phase.

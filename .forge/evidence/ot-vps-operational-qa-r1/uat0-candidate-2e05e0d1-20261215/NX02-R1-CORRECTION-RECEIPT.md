# ONE TALIBON — `NX-02-R1` Frontend Lifecycle Correction Receipt (`2e05e0d1`)

- **Date:** 15 December 2026 PHT
- **Governing Directive:** [engineering-hub#202#issuecomment-7697790247](https://github.com/Project-Intra-Smithy/engineering-hub/issues/202#issuecomment-7697790247) (paired memory `89d7fb119feb5035e63abe34ee138dd975a69e0e`)
- **Paired Issue Receipt:** [engineering-hub#202#issuecomment-7708281704](https://github.com/Project-Intra-Smithy/engineering-hub/issues/202#issuecomment-7708281704)
- **Governance:** `OperationForge GLOBAL_SUPERVISED` (`L1_SUPERVISED`) @ `86238cd6eb86aafa9477535014fab3e46a5573c7` + `Ponytail full`
- **Target PR:** Draft [PR #90](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/90) (`fix/pilot-ui-and-live-poll-polish`)
- **Exact Frozen Candidate:** `2e05e0d136b51c5a794d89deed2870974fd59510` (tree `670a1ad28904dd903c860b6b66d417ae881cecad`)
- **Preserved Refs:**
  - Prior PR #90 head (`NX-01` accepted): `396003b4c83f30d9c8dcb265061dd5e4f7ed53c5` (tree `f2276ef7e30805ead6483996abe40043cd58be73`)
  - Prior UAT0 frozen head: `d0ad7fb32dad17f7cc190fc22d2d06a8d9a1d605` (tree `bba8392367e0063af270a91e91f2b6cf672b4b35`)
  - Pre-change baseline `origin/baseline/uat0-pre-change-e232aaeb`: `e232aaeb156a09c4cb248b765cbbcdcf96cbe927`
  - Canonical `origin/main`: `4472bf980bac4504f7da1deabbca6086bf707ac0`
  - Live VPS: untouched (`sha256:e6d5b4b15b081a228603214dbdf571fe46b06402fe0bbd33b9d2c867c4b2bdc8`, `WORK_REQUEST_REMINDERS_ENABLED=false`, 0 timers)

## Changed Paths vs `396003b4` (2 frontend files ONLY; 0 backend changes; 17 vs `e232aaeb`, 27 vs `main`, 0 migrations, 0 lockfiles)

1. `resources/js/pages/Transactions/Show.tsx` — Added unified `createTransactionLiveLifecycle` coordinating `/transactions/{id}/live` polling and `createLiveEvidenceReconciler` under one dominant authorization-expiry state with shared epoch/sequence guards and linked `AbortController` cancellation, halted `useVisiblePolling` while expired (`!form.processing && liveState !== 'expired'`), consistently suppressed all workflow controls when expired behind a read-only `data-lifecycle-state="expired"` notice + `transition()` expiry guard, and restored state only on fresh server-authenticated Inertia prop reset.
2. `tests/Frontend/work-request-live-evidence-and-shell-ux.test.mjs` — Added executable behavioral unit tests covering bidirectional expiry cancellation (`/live`→`/evidence` and `/evidence`→`/live`), late settlement suppression (`200`, `401`/`403`/`419`, error), idle-efficiency preservation, and authenticated `reset()` recovery, plus `Show.tsx` contract assertions.

## Exact-Candidate Verification

- **Hosted CI (`14/14 PASS`, `TESTED`):**
  - `Functional completion - Protected PG16` Run `49349263045` (`12/12 success`): `Traceability Core full` Job `151865669344` `OK (928 tests, 13176 assertions)`, `FEATURE_CORE_WITH_PROTECTED_REGISTRY=PASS`, `OPS009_REGISTRY_REGRESSION_BASELINE=VERIFIED_N03_PG16`; `Traceability Core focused` Job `151865668952` `verify-persistent-successor.py` PASS, `0` Composer advisories (`--locked` and `--locked --no-dev`), `M3_PINT_FORMAT=PASS`.
  - `TCDS Phase A presentation evidence` Run `49349263018` (`2/2 success`): `presentation` Job `151865668278` (`142/142` frontend tests, `9/9` UX, `10/10` AJ home auth, builds & browser evidence PASS) + `canonical-runtime` Job `151865667876` (`success`).
- **Integrated Isolated Least-Privilege PG16 Browser Regression (`RUNTIME_OBSERVED`):**
  - Raw receipt: [`nx02-r1-browser-receipt.json`](nx02-r1-browser-receipt.json)
  - Screenshots: [`01-expired-controls-suppressed.png`](01-expired-controls-suppressed.png), [`02-authenticated-reset-restored.png`](02-authenticated-reset-restored.png)
  - Verified: preserved transient `500` retry & `0` idle fetches; `/live 401` aborted in-flight `/evidence`, suppressed late payload, hid all `5` controls (`0` remaining), and halted polling (`0` calls over `9s`); `/evidence 403` aborted in-flight `/live`, hid all `9` receiving controls (`0` remaining), and halted polling (`0` calls over `6s`); authenticated server visit reset cleared expiry, restored `Updates current`, resumed polling, and restored server-authorized workflow controls (`5` on `MPDO`, `10` on `ENG`); `pageErrors: []`.
- **Municipal Acceptance:** Candidate-specific municipal acceptance remains unestablished (`0/21`). Engineer's separate note of Sir Gerry's reported 21 Phase 0 pass remains preserved separately without transfer.
- **Next Safe Action:** Targeted `Kirion-Nox` recheck limited to `NX-02-R1` on Draft PR #90 `2e05e0d136b51c5a794d89deed2870974fd59510`. No automatic merge or deployment.

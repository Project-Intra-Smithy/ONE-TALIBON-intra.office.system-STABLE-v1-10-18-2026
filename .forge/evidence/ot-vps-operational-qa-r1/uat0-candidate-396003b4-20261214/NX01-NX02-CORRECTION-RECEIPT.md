# ONE TALIBON — `UAT0-NX-01` & `UAT0-NX-02` Corrective Receipt (`396003b4`)

- **Date:** 14 December 2026 PHT
- **Governing Directive:** [engineering-hub#202#issuecomment-7677766364](https://github.com/Project-Intra-Smithy/engineering-hub/issues/202#issuecomment-7677766364) (paired memory `3e5d4b3dee7b6467b1277667c83feaf7627fd3bd`)
- **Paired Issue Receipt:** [engineering-hub#202#issuecomment-7697268967](https://github.com/Project-Intra-Smithy/engineering-hub/issues/202#issuecomment-7697268967)
- **Governance:** `OperationForge GLOBAL_SUPERVISED` (`L1_SUPERVISED`) @ `86238cd6eb86aafa9477535014fab3e46a5573c7` + `Ponytail full`
- **Target PR:** Draft [PR #90](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/90) (`fix/pilot-ui-and-live-poll-polish`)
- **Exact Consolidated Candidate:** `396003b4c83f30d9c8dcb265061dd5e4f7ed53c5` (tree `f2276ef7e30805ead6483996abe40043cd58be73`)
- **Preserved Refs:**
  - Prior frozen PR #90 head (in Git history): `d0ad7fb32dad17f7cc190fc22d2d06a8d9a1d605` (tree `bba8392367e0063af270a91e91f2b6cf672b4b35`)
  - Pre-change baseline `origin/baseline/uat0-pre-change-e232aaeb`: `e232aaeb156a09c4cb248b765cbbcdcf96cbe927`
  - Canonical `origin/main`: `4472bf980bac4504f7da1deabbca6086bf707ac0`
  - Live VPS: untouched (`sha256:e6d5b4b15b081a228603214dbdf571fe46b06402fe0bbd33b9d2c867c4b2bdc8`, `WORK_REQUEST_REMINDERS_ENABLED=false`, 0 timers)

## Changed Paths vs `d0ad7fb3` (4 files; 17 vs `e232aaeb`, 27 vs `main`, 0 migrations, 0 lockfiles)

1. `app/Services/TransactionWorkflowService.php` — `resolveAuthoritativeRevisionTargetDepartment()` enforced across both `transitionWithinTransactionWithEvent()` and `transitionWithEventOnConnection()`, failing closed (`ValidationException` / HTTP 422 on `target_department_id`) if `submit_output` is absent/invalid or client supplies a mismatched office.
2. `resources/js/pages/Transactions/Show.tsx` — `createLiveEvidenceReconciler` state-machine controller reconciling transient HTTP/network errors on subsequent `/live` polls (even with `events: []`) and executing an immediate single follow-up catch-up refresh when newer events arrive mid-flight, with `AbortController` reset/unmount cleanup, `401`/`403`/`419` halt, `0` idle fetches when synced, and `0` `router.reload`.
3. `tests/Feature/WorkRequests/WorkRequestOriginAcceptanceD01Test.php` — dual-path authoritative revision target & fail-closed regression coverage (HTTP + `transitionWithEventOnConnection()` + forwarded `ENG→MBO` + D01 reversal + missing `submit_output`).
4. `tests/Frontend/work-request-live-evidence-and-shell-ux.test.mjs` — contract + executable behavioral tests for `createLiveEvidenceReconciler` (idle efficiency, HTTP 500, network throw, overlapping arrival catch-up, reset abort/stale discard, auth expiry halt).

## Exact-Candidate Verification

- **Hosted CI (`14/14 PASS`, `TESTED`):**
  - `Functional completion - Protected PG16` Run `49274068347` (`12/12 success`): `Traceability Core full` Job `151599496311` `OK (928 tests, 13176 assertions)`, `FEATURE_CORE_WITH_PROTECTED_REGISTRY=PASS`, `OPS009_REGISTRY_REGRESSION_BASELINE=VERIFIED_N03_PG16`; `Traceability Core focused` Job `151599496333` `verify-persistent-successor.py` PASS, `0` Composer security advisories (`--locked` and `--locked --no-dev`), `M3_PINT_FORMAT=PASS`; all remaining jobs (`broker`, `roles`, `g2a-roles`, `c01`, `c02`, `iam-cross-session`, `p0-cross-session`, `task-cross-session`, `browser`, `aggregate gate`) `success`.
  - `TCDS Phase A presentation evidence` Run `49274068476` (`2/2 success`): `presentation` Job `151599496418` (`141/141` frontend tests, `9/9` UX, `10/10` AJ home auth, builds & browser evidence PASS) + `canonical-runtime` Job `151599496689` (`success`).
- **Isolated Least-Privilege PG16 Browser Verification (`RUNTIME_OBSERVED`):**
  - Raw receipt: [`nx01-nx02-browser-receipt.json`](nx01-nx02-browser-receipt.json)
  - Visual screenshot: [`nx02-recovered-and-overlap-synced.png`](nx02-recovered-and-overlap-synced.png)
  - Verified: `tamperedTargetRejected422: true` (`422`), `authorizedUiReturnRoutedToEng: true`, `failedRefreshRecoveredAutomatically: true` (injected `500` Call #2 → automatic retry `200` Call #3 in `+4.016s`), `zeroIdleFetchesAfterRecovery: true`, `overlappingEventCaughtUpWithoutReload: true` (held Call #4 → immediate catch-up Call #5 `200`), `zeroIdleFetchesAfterOverlap: true`, `pageErrors: []`.
- **Preserved Scope from `d0ad7fb3` (`#7675928293` / `8e1c7bd6`):** IAM activation/recovery/MFA, D01 N03 custody close/PDF generation, D04 reminder scheduler/concurrency, and multi-viewport shell layouts were untouched and continue passing full hosted PG16 CI.
- **Municipal Acceptance:** Candidate-specific municipal acceptance remains unestablished (`0/21`). Engineer's separate note that Sir Gerry reported 21 Phase 0 items passed is preserved separately without transferring it to `396003b4c83f30d9c8dcb265061dd5e4f7ed53c5`.
- **Next Safe Action:** Targeted `Kirion-Nox` re-acceptance of `UAT0-NX-01` and `UAT0-NX-02` on Draft PR #90 `396003b4c83f30d9c8dcb265061dd5e4f7ed53c5`. No automatic merge or deployment.

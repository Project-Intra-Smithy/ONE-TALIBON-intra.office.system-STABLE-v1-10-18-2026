# ONE TALIBON — Cycle 2 Work Requests Qualification Evidence (`OT-POST-UAT0-WORK-REQUESTS-R1`)

- **Mission:** `OT-POST-UAT0-WORK-REQUESTS-R1` (Post-UAT0 Cycle 2 — Work Requests)
- **Executor:** Antigravity Alpha — Machine 1 (`OperationForge GLOBAL_SUPERVISED` / `L1_SUPERVISED` @ `86238cd6eb86aafa9477535014fab3e46a5573c7`)
- **Product Repository:** `Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026` (ID `1424461325`)
- **Canonical Main Base:** `e7cb30ca5e326dd2421291ce2e9d1b95aeaf5216` (tree `c87db3d226cfd15504f4ca2d5796871999e778e3`)
- **Feature Branch:** `feat/post-uat0-work-requests-r1`
- **Draft PR:** https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/100
- **Frozen Candidate Commit SHA:** `38e6ac85bca5b64cc3fec5560d170b59d98f248a`
- **Frozen Candidate Tree SHA:** `54d032b18653ab3f9089b31fc9800e1b2656b8aa`
- **Governing Records:**
  - Execution Release: https://github.com/Project-Intra-Smithy/engineering-hub/issues/203#issuecomment-7721699693
  - Maintainer Clarification: https://github.com/Project-Intra-Smithy/engineering-hub/issues/203#issuecomment-7721036421
  - Issue START Contract: https://github.com/Project-Intra-Smithy/engineering-hub/issues/203#issuecomment-7720342786
  - Shared-Source Ownership Contract: https://github.com/Project-Intra-Smithy/engineering-hub/issues/203#issuecomment-7720336327

## 1. Exact-Candidate Hosted CI Results (`15/15 PASS` on `38e6ac85bca5b64cc3fec5560d170b59d98f248a`)

| Workflow | Run ID | Result | Observed Evidence |
| --- | --- | --- | --- |
| **Functional completion - Protected PG16** | [`49460957538`](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49460957538) | **12/12 PASS** | `full`: `OK (945 tests, 13748 assertions)`, `M3_PINT_FORMAT=PASS`, `FEATURE_CORE_WITH_PROTECTED_REGISTRY=PASS`; `g2a-roles`, `roles`, `broker`, `focused`, `browser`, `c01`, `c02`, `iam-cross-session`, `task-cross-session`, `p0-cross-session`, `aggregate gate` all PASS |
| **TCDS Phase A presentation evidence** | [`49460957448`](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49460957448) | **2/2 PASS** | `canonical-runtime` PASS; `presentation` PASS (`152/152` frontend contracts, TypeScript & Vite build) |
| **Persistent installation - PG16 fresh and upgrade** | [`49461013886`](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49461013886) | **1/1 PASS** | `Persistent fresh/upgrade qualification PASS: 548 checks` (fresh 0→70, unregistered 54→70, independent security contract regeneration match, bounded successor check PASS) |

## 2. Independent Isolated PG16, Least-Privilege `kirion_g1b_app`, & Registered Upgrade Evidence

- **Registered 69→70 Upgrade & Atomic Predecessor-Drift Refusal (`38e6ac85`):** [`registered-69-to-70-upgrade-receipt.json`](./registered-69-to-70-upgrade-receipt.json) — **10/10 PASS** on isolated TLS/SCRAM PostgreSQL 16:
  - Installs exact registered 69-migration baseline (`e7cb30ca`), seeds preserved office/user/employee/assigned transaction records, verifies unauthorized predecessor drift (`GRANT DELETE ON calendar_authorities TO kirion_g1b_app`) is refused atomically with zero schema mutation (`migrations == 69`), executes registered 69→70 forward upgrade with `existing_identity_preserved: true`, verifies preserved transaction and deterministic `assignment_sequence = 1` backfill, confirms `work_request_validation_delegates` creation, and verifies idempotent 70 rerun.
- **Standalone Non-`RefreshDatabase` `kirion_g1b_app` Lifecycle Proof:** [`kirion-g1b-app-lifecycle-proof.json`](./kirion-g1b-app-lifecycle-proof.json) — **6/6 PASS** executing directly as least-privilege `kirion_g1b_app`:
  - Atomic revocation & non-auto-restore on transfer, rollback coherence, atomic revocation & non-auto-restore on suspension, atomic revocation on department deactivation, `DELETE` denied on `work_request_validation_delegates`, and grant-column `UPDATE` denied on `work_request_validation_delegates`.
- **Local Real 9-Role N03 PHPUnit (Cycle 2 + D01):** `7/7 PASS` (`228 assertions`) including real N03 closure by both Department Head and designated same-office Alternate Validator, PostgreSQL `ops009_verify_close_audit()` no-self-approval + alternate-delegate verification, terminal DB revocation trigger, and Calendar deadline projection completion sync.
- **Local Frontend Verification:** `npm run types:check` PASS, `npm run build` PASS, `node --test tests/Frontend/*.test.mjs` **152/152 PASS**.

## 3. Authenticated Desktop & Mobile Chromium Browser Evidence (`kirion_g1b_app` + Real N03 Broker)

Receipt: [`browser/browser-receipt.json`](./browser/browser-receipt.json) — **4/4 journeys PASS**, `0` console/page errors, `0px` mobile horizontal overflow (`390×844`):

1. [`browser/01-requester-same-office-created.png`](./browser/01-requester-same-office-created.png) — Requester creates `intra_office_direct` same-department colleague request (`Same-Office Request` badge, `Planning → Planning`, `Awaiting acknowledgment`).
2. [`browser/02-colleague-acknowledged.png`](./browser/02-colleague-acknowledged.png) — Assigned colleague acknowledges assignment (`Acknowledged` timestamp + `Assignment Acknowledged` event).
3. [`browser/03-head-validation-alternates.png`](./browser/03-head-validation-alternates.png) — Department Head opens `Alternate Work Request Validators` drawer on `/transactions` and designates same-office colleague.
4. [`browser/04-head-submitter-no-self-approval.png`](./browser/04-head-submitter-no-self-approval.png) — Department Head reassigns to self, marks for review, and submits output (`For Acceptance`); zero self-approval / self-revision controls rendered.
5. [`browser/05-alternate-closed-desktop.png`](./browser/05-alternate-closed-desktop.png) — Designated Alternate Validator independently validates and closes via real N03 custody (`Closed`, 6-event audit trail, downloadable `work-request-completion.pdf`).
6. [`browser/06-alternate-closed-mobile.png`](./browser/06-alternate-closed-mobile.png) — Responsive mobile `390×844` view with `0px` horizontal overflow.

## 4. Non-Destructive Feature Reversal

- Setting `WORK_REQUEST_INTRA_OFFICE_DIRECT_ENABLED=false` stops creation of new same-department colleague requests (and hides own office from `WorkRequestCreationOptions`) while preserving 100% visibility, acknowledgment, reassignment, output submission, revision, and N03 closure for all in-flight `intra_office_direct` records. No destructive schema rollback is required or permitted.

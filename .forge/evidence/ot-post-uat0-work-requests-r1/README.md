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

---

## 5. Bounded Corrective Successor (`NX-100-01` & `NX-100-02`)

- **Governing Corrective Directive:** https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/100#issuecomment-7724583085 (addressing Kirion-Nox review [`#pullrequestreview-6344928945`](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/100#pullrequestreview-6344928945))
- **Preserved Prior Candidate:** `38e6ac85bca5b64cc3fec5560d170b59d98f248a` (tree `54d032b18653ab3f9089b31fc9800e1b2656b8aa`, evidence `aa1603000086012e9f99b4a93f8d9acbead2cc12`)
- **Successor Commit SHA:** `b7c721d98d0eb4bed65d74e25e899d2f3f78e61d`
- **Successor Tree SHA:** `80095de5f4a93b1efaec696b0a5dcb141cf7ad31`
- **Exact Corrective Changed Paths (7 files; zero schema/migration/security-contract/N03/Calendar-architecture churn):**
  - Added `app/Services/WorkRequestCalendarProjectionReconciler.php`
  - Added `app/Console/Commands/ReconcileWorkRequestCalendarProjectionsCommand.php`
  - Modified `app/Services/TransactionEvidenceService.php`
  - Modified `routes/console.php`
  - Modified `scripts/ci/verify-persistent-successor.py`
  - Renamed `tests/Feature/WorkRequests/WorkRequestCycle2AssignmentAndPeerTest.php` → `tests/Feature/WorkRequests/WorkRequestDirectAssignmentAndValidationTest.php`
  - Renamed `tests/Frontend/work-request-cycle2-peer-and-validation.test.mjs` → `tests/Frontend/work-request-direct-assignment-and-validation.test.mjs`

### Exact-Head Hosted CI on `b7c721d98d0eb4bed65d74e25e899d2f3f78e61d` (`15/15 PASS`, First Try, Zero Reruns)

| Workflow | Run ID | Result | Observed Evidence |
| --- | --- | --- | --- |
| **Functional completion - Protected PG16** | [`49471591523`](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49471591523) | **12/12 PASS** | `full`: `OK (946 tests, 13766 assertions)` (includes new `NX-100-01` outage/recovery/idempotency test), `M3_PINT_FORMAT=PASS`, `FEATURE_CORE_WITH_PROTECTED_REGISTRY=PASS`; all 12 jobs green |
| **TCDS Phase A presentation evidence** | [`49471591551`](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49471591551) | **2/2 PASS** | `canonical-runtime` PASS; `presentation` PASS (`152/152` frontend contracts discovering renamed `work-request-direct-assignment-and-validation.test.mjs`) |
| **Persistent installation - PG16 fresh and upgrade** | [`49471583197`](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49471583197) | **1/1 PASS** | `Persistent fresh/upgrade qualification PASS: 548 checks` + `Persistent successor: ... PASS` |

### Local Isolated PG16 Requalification (`b7c721d98d0eb4bed65d74e25e899d2f3f78e61d`)
- Real 9-role N03 PHPUnit (`WorkRequestDirectAssignmentAndValidationTest` + `WorkRequestOriginAcceptanceD01Test`): **8/8 PASS (246 assertions)** — verifies simulated Calendar outage during real N03 closure returns HTTP `302` + accurate completion flash (no 500), preserves committed N03 receipt & `transactions.status = 'closed'`, observes durable PG drift (`calendar_events.status = 'scheduled'`), reports failure honestly via `work-requests:reconcile-calendar-projections` while outage persists, heals to `completed` once healthy, and confirms repeat reconciliation is strictly idempotent (`checked=0 reconciled=0 failed=0`, 1 row).
- Least-privilege `kirion_g1b_app` runtime execution of `php artisan work-requests:reconcile-calendar-projections`: **PASS** (`checked=0 reconciled=0 failed=0`).
- Local Pint, PHP lint, `node --test tests/Frontend/*.test.mjs` (**152/152 PASS**), and `verify-persistent-successor.py` + `--self-test`: **PASS**.
- Browser screenshots (`01..06-*.png`), `kirion-g1b-app-lifecycle-proof.json` (`6/6`), and `registered-69-to-70-upgrade-receipt.json` (`10/10`) remain valid from preserved predecessor `38e6ac85` (zero UI, migration, role-grant, or security-catalog changes in `b7c721d9`).


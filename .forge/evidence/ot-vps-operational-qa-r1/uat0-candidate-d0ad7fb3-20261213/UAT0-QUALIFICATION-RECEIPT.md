# ONE TALIBON — Bounded UAT0 Completion Qualification Receipt

- **Date:** 13 December 2026 PHT
- **Authority:** Engineer Kirch Ivan Balite ([engineering-hub#202#issuecomment-7660286352](https://github.com/Project-Intra-Smithy/engineering-hub/issues/202#issuecomment-7660286352), [#7660295186](https://github.com/Project-Intra-Smithy/engineering-hub/issues/202#issuecomment-7660295186))
- **Writer:** Antigravity (`OperationForge GLOBAL_SUPERVISED` / `L1_SUPERVISED` @ `86238cd6eb86aafa9477535014fab3e46a5573c7`, Ponytail full)
- **Consolidated Candidate:** Draft [PR #90](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/90), branch `fix/pilot-ui-and-live-poll-polish`
  - **HEAD SHA:** `d0ad7fb32dad17f7cc190fc22d2d06a8d9a1d605`
  - **Tree SHA:** `bba8392367e0063af270a91e91f2b6cf672b4b35`
- **Preserved Pre-Change Baseline (unchanged):** `origin/baseline/uat0-pre-change-e232aaeb` @ `e232aaeb156a09c4cb248b765cbbcdcf96cbe927` (tree `5704eaa29d91696e9bced1050d1071b32dabde13`)
- **Canonical `origin/main` (unchanged):** `4472bf980bac4504f7da1deabbca6086bf707ac0` (tree `d2d29d32f6fd57be1a76a7345425ffafd1d3f089`)
- **Live VPS (`https://devtestportal.talibonbohol.com`, `srv2146360`) — Untouched (`RUNTIME_OBSERVED` read-only):**
  - Image: `sha256:e6d5b4b15b081a228603214dbdf571fe46b06402fe0bbd33b9d2c867c4b2bdc8`
  - `WORK_REQUEST_REMINDERS_ENABLED=false`, zero reminder timers (only `one-talibon-health.timer`)
  - `health.py`: `issues: []`, `tls_login_http: "200"`, `app`/`db` healthy (`restarts: 0`)
- **Human Municipal UAT Acceptance:** `0/21` (engineering verification only; never self-awarded)

---

## 1. Hosted CI Qualification (`d0ad7fb32dad17f7cc190fc22d2d06a8d9a1d605`)

- **Functional completion - Protected PG16** (Run `49032921415`): **12/12 PASS**
  - `Traceability Core full` (Job `150820926077`): **`OK (927 tests, 13147 assertions)`**, 0 failures, 0 errors
  - Composer audits (`--locked` and `--locked --no-dev`): **0 security vulnerability advisories**
  - Pint (`M3_PINT_FORMAT=PASS`), Persistent successor guard (`verify-persistent-successor.py` + `--self-test` PASS), `OPS009_REGISTRY_REGRESSION_BASELINE=VERIFIED_N03_PG16`
  - All other PG16 jobs PASS: `g2a-roles` (`150820925786`), `c02` (`150820926036`), `c01` (`150820926044`), `roles` (`150820926087`), `focused` (`150820926091`), `browser` (`150820926113`), `task-cross-session` (`150820926116`), `iam-cross-session` (`150820926128`), `broker` (`150820926133`), `p0-cross-session` (`150820926175`), `aggregate gate` (`150822040458`)
- **TCDS Phase A presentation evidence** (Run `49032921331`): **2/2 PASS** (`presentation` Job `150820925440`, `canonical-runtime` Job `150820925762`) — **14/14 total hosted CI checks PASS**
- **Local Verification (`d0ad7fb3`):** `php -l`, `pint --test`, `npx tsc --noEmit` (0 errors), `node --test tests/Frontend/*.test.mjs` (`140/140 PASS`), `verify-persistent-successor.py` + `--self-test` PASS.

---

## 2. Bounded Delta Summary (Zero Migrations, Zero Dependency Churn)

- **Total vs `main` (`4472bf98`):** 27 bounded files (PR #90 baseline + UAT0 D01/D04).
- **Delta vs preserved baseline (`e232aaeb`):** 17 bounded files, 0 migrations, 0 `composer.json`/`composer.lock`/`package.json` edits:
  - `config/workflow.php`
  - `app/Domain/Workflow/WorkflowDefinitionResolver.php`
  - `app/Domain/Workflow/Authorization/TransactionAccessDecider.php`
  - `app/Domain/Workflow/Listeners/NotifyWorkflowTransactionMutation.php`
  - `app/Http/Requests/TransitionWorkRequestRequest.php`
  - `app/Policies/TransactionPolicy.php`
  - `app/Services/TransactionEvidenceService.php`
  - `app/Services/TransactionLiveQuery.php`
  - `app/Services/TransactionWorkflowService.php`
  - `app/Console/Commands/SendWorkRequestDueRemindersCommand.php`
  - `resources/js/lib/format.ts`
  - `resources/js/components/ui/StatusBadge.tsx`
  - `resources/js/pages/Transactions/Show.tsx`
  - `scripts/ci/verify-persistent-successor.py`
  - `tests/Feature/WorkRequests/WorkRequestOriginAcceptanceD01Test.php`
  - `tests/Feature/WorkRequestOverdueAndReminderTest.php`
  - `tests/Frontend/work-request-live-evidence-and-shell-ux.test.mjs`

---

## 3. Before/After Performance & Dual-Session Latency Measurements

Measured under isolated local dual-worker PHP (`127.0.0.1:18090` / `18091`) + disposable PG16 (`talibon_portal_test`, least-privilege `kirion_g1b_app` + `n03_*` roles), compared against the pre-UAT0 PR #90 baseline (`e232aaeb`) and live canonical `main` (`4472bf98`):

| Metric | Live `main` (`4472bf98`, HTTPS VPS) | Baseline `e232aaeb` (Local PG16 dual-session) | Candidate `d0ad7fb3` (Local PG16 dual-session) | Notes |
|---|---|---|---|---|
| Work Request submit (cold browser form) | N/A (single scripted submit) | `6,277 ms` | `1,124 ms` (`2,470 ms` on `f43a62fd`) | Direct backend `TransactionWorkflowService::create()` measured `406.8 ms` |
| Work Request submit (warm browser form) | N/A | N/A | `1,922 ms` (`2,066 ms` on `f43a62fd`) | Includes Inertia redirect + page hydration |
| Dual-session notification latency (create → ENG) | `60s` poll interval | `3,602 ms` | `8,590 ms` | Bounded by `10s` poll interval (`AppLayout.tsx`) |
| Dual-session live DOM evidence refresh (`submit_output` → MPDO) | Manual reload required | `7,778 ms` – `12,870 ms` | `4,513 ms` | Zero reload; `d01-output-v1.pdf` + controls appeared live via `/evidence` JSON |
| Dual-session notification latency (`submit_output` → MPDO) | N/A (new D01) | N/A | `8,639 ms` | Distinct title `Output submitted for acceptance` |
| Dual-session notification latency (`return_for_revision` → ENG) | N/A (new D01) | `16,272 ms` (return) | `10,218 ms` | Distinct title `Returned for revision` |
| N03 Custody Accept & Close (`d01N03AcceptCloseMs`) | ~2s | N/A | `1,967 ms` | Full `WorkRequestN03CloseService` + completion PDF |
| Idle polling efficiency (`/evidence` fetches during idle `/live` polls) | N/A | `0` idle fetches (`16` idle polls, `6` event polls → `6` fetches) | `0` idle fetches (`14` idle polls, `4` event polls → `4` fetches) | Zero wasted evidence fetches while idle |

---

## 4. Verified Individual Reversal Conditions (D01–D04)

| Decision | Provisional UAT0 Rule | Individual Reversal Procedure | Automated / Runtime Verification Proof |
|---|---|---|---|
| **D01** | `WORK_REQUEST_ORIGIN_ACCEPTANCE_ENABLED=true` overlays `submit_output` (`for_review` → `for_acceptance`, receiving office) and `return_for_revision` / N03 `close` (`for_acceptance` → `returned` / `closed`, originating head) for ordinary `For Information` `internal_request` only. | Set `WORK_REQUEST_ORIGIN_ACCEPTANCE_ENABLED=false` (default). Zero schema rollback required. New `submit_output` transitions stop immediately (`403`/`422`); historical closed receipts remain untouched; already in-flight `for_acceptance` items stay explicitly reconcilable (`Accept & Close` via N03 OR `Return for Revision` with notification rule resolved from `event->previous_status`) so zero records are orphaned. | `WorkRequestOriginAcceptanceD01Test::test_d01_preserves_mayor_workflow_and_supports_clean_reversal_with_inflight_reconciliation` (**PASS** in Hosted PG16 CI Job `150820926077`) |
| **D02** | Existing Mayor `For Approval` workflow and office-scoped heads preserved untouched; no new privilege or blanket authority added. Synthetic Mayor fixture only in isolated staging. | Pause affected approval path via reviewed scoped change; existing historical Mayor decisions and audit trail remain intact. No D01/D04 code alters Mayor authorization. | `WorkRequestOriginAcceptanceD01Test` confirms `submit_output` is `403` on `For Approval` + synthetic Mayor `approve` works; `rehearse-uat0-21-item.mjs` confirmed `d02MayorApprovalPreserved: true` (`04-d02-mayor-approved.png`). |
| **D03** | Existing employee/account creation, assignment, and reassignment preserved; zero HRMO/ICT role expansion. | Scoped corrective change if regression arises; identity, activation, and assignment history remain intact. | Unchanged IAM/assignment policies verified by `Traceability Core iam-cross-session` (`150820926128`), `task-cross-session` (`150820926116`), and `WorkRequestOriginAcceptanceD01Test`. |
| **D04** | `SendWorkRequestDueRemindersCommand` delivers overdue reminders to eligible current assignee **plus** eligible current office head(s) (deduplicated, transactional `lockForUpdate()` re-verification at delivery, zero cross-office leak, idempotent retries). | Set `WORK_REQUEST_REMINDERS_OVERDUE_INCLUDE_HEADS=false` (reverts overdue audience to assignee-only) OR `WORK_REQUEST_REMINDERS_ENABLED=false` and keep scheduler disabled (stops all scheduled reminders). Existing notifications & audit logs preserved. Live VPS already remains `WORK_REQUEST_REMINDERS_ENABLED=false` with zero reminder timer. | `WorkRequestOverdueAndReminderTest` (**PASS** in Hosted PG16 CI Job `150820926077`: verifies both reversal toggles, head-assignee deduplication, cross-office non-leak, reassignment/closure eligibility, and idempotency) + disposable PG16 Run 1=`2` (`[3,4]`), Run 2=`0`. |

---

## 5. Complete 21-Item Engineering Verification Matrix (Human Municipal UAT: 0/21)

*Note: All checks below are engineering verification (`TESTED` / `RUNTIME_OBSERVED`) on exact candidate `d0ad7fb32dad17f7cc190fc22d2d06a8d9a1d605` (isolated PG16 + dual-session Chromium + 14/14 hosted CI), plus preserved read-only live continuity on `4472bf98`. Municipal UAT acceptance remains `0/21`.*

| # | Checklist Item | Candidate SHA & Env | Role(s) | Actual Action | Expected vs Observed | Evidence | Eng Status | Blocker / Remaining Gap |
|---|---|---|---|---|---|---|---|---|
| 1 | Employee login/logout | `d0ad7fb3` (Isolated PG16 + Chromium) | MPDO Head, ENG Head, ENG Staff, Mayor, Budget, Sysadmin | Password + real TOTP MFA sign-in across 6 accounts & clean sign-out to `/login` | Expected MFA gate + clean logout; observed 6/6 sign-ins & `item01CleanLogout: true` | `uat0-21-item-receipt.json`, CI `iam-cross-session` (`150820926128`) | **PASS** | Human UAT pending (`0/21`) |
| 2 | Role-based permissions | `d0ad7fb3` (Isolated PG16 + Hosted CI) | MPDO Head, ENG Head, ENG Staff, Budget Head (outsider), Mayor | Tested D01 `submit_output`/`close`/`return_for_revision`, staff non-close, outsider 403 on `/live`, `/evidence`, `/transactions/{id}`, `/documents/{id}` | Expected strict role/office isolation; observed `outsiderBudgetDenied403All: true`, receiving-head direct close `403`, non-origin close `403` | `uat0-21-item-receipt.json`, `WorkRequestOriginAcceptanceD01Test`, CI `roles`/`g2a-roles` | **PASS** | Human UAT pending (`0/21`) |
| 3 | Administrator account | `d0ad7fb3` (Isolated PG16) + `4472bf98` (Live read-only) | `sysadmin` | Signed in with MFA; navigated `/dashboard`, `/admin`, `/audit`, `/departments` | Expected full admin visibility without altering credentials/MFA; observed `item03AdminDashboardAdminAudit: true` + live `sysadmin` untouched | `uat0-21-item-receipt.json`, live `health.py` | **PASS** | Preserve live `sysadmin` MFA/credentials |
| 4 | Password reset/recovery | `d0ad7fb3` (Hosted PG16 CI) | Authenticated / recovery actors | Verified via existing IAM password/activation/MFA recovery feature suites in `Traceability Core full` & `iam-cross-session` (no live `sysadmin` reset) | Expected password/activation/recovery guards pass; observed `927/927` PASS including IAM suites | CI `full` (`150820926077`), `iam-cross-session` (`150820926128`) | **PARTIAL** | Browser end-to-end one-time activation/password reset UI not re-run in `rehearse-uat0-21-item.mjs` (automated backend/IAM tests PASS); human UAT pending |
| 5 | Create/submit request | `d0ad7fb3` (Isolated PG16 + Chromium) | MPDO Head | Submitted 2 real browser work requests (cold `1,124 ms`, warm `1,922 ms`) via `/transactions/create` | Expected persisted request + redirect + live ENG arrival; observed `TAL-2026-000002` & `TAL-2026-000003` created cleanly | `uat0-21-item-receipt.json` | **PASS** | Human UAT pending (`0/21`) |
| 6 | Receiving-office routing | `d0ad7fb3` (Isolated PG16 + Chromium) | MPDO Head, ENG Head | Routed MPDO → ENG → `submit_output` → MPDO → `return_for_revision` → ENG → `submit_output` → MPDO | Expected accurate current office & bare `/transactions` Overview; observed `engBareTransactionsShowsD01: true` + all 8 transitions | `uat0-21-item-receipt.json`, `01`–`03` screenshots | **PASS** | Human UAT pending (`0/21`) |
| 7 | Personnel assignment | `d0ad7fb3` (Isolated PG16 + Chromium) | ENG Head, ENG Staff | Assigned `TAL-2026-000002` to `Lito Villanueva` via UI dropdown; verified D03 preserved | Expected employee assigned & audited; observed `Assign` event `Assigned to Lito Villanueva` persisted | `02-d01-mpdo-for-acceptance-live.png`, CI `full` | **PASS** | Human UAT pending (`0/21`) |
| 8 | Approval/return | `d0ad7fb3` (Isolated PG16 + Chromium) | MPDO Head, ENG Head, Synthetic Mayor | Executed D01 reasoned `return_for_revision` (`TAL-2026-000002`) AND D02 `Send to Mayor` → synthetic Mayor `Approve` (`TAL-2026-000003`) | Expected both D01 revision and D02 Mayor approval work; observed `d01RevisionNotificationTitle: true`, `d02MayorApprovalPreserved: true` | `03-d01-mpdo-closed-n03-all-evidence.png`, `04-d02-mayor-approved.png` | **PASS** | Real municipal Mayor authority requires Talibon decision (MDR-03) |
| 9 | Status/progress | `d0ad7fb3` (Isolated PG16 + Chromium) | MPDO Head, ENG Head | Verified `Submitted` → `For Review` → `For Acceptance` → `Returned` → `For Review` → `For Acceptance` → `Closed` badges & timestamps (`Received` vs `Completed`) | Expected humanized `For Acceptance` status & live DOM updates without reload; observed `4,513 ms` live DOM refresh | `02-d01-mpdo-for-acceptance-live.png`, `03-d01-mpdo-closed-n03-all-evidence.png` | **PASS** | Human UAT pending (`0/21`) |
| 10 | Supporting uploads | `d0ad7fb3` (Isolated PG16 + Chromium + Linux CI) | ENG Head, MPDO Head | Uploaded `d01-output-v1.pdf` and `d01-output-v2.pdf` during `submit_output`; verified live appearance in Routing History & right-hand `Workflow & completion evidence` without reload | Expected both PDFs attached & rendered live; observed `d01OutputPdfAppearedLiveWithoutReload: true` & `d01ClosedWithAllEvidence: true` | `02`–`03` screenshots, `WorkRequestOriginAcceptanceD01Test`, CI `full` | **PASS** | Note: Windows local rehearsal hit POSIX `0600` fail-closed `404` on `REGISTRY_V1` completion PDF egress; Linux CI (`c02`/`broker`/`full`) & live Linux VPS (`4472bf98`) prove `200 OK` PDF download |
| 11 | Completion/closure | `d0ad7fb3` (Isolated PG16 + Hosted Linux CI) | MPDO Head (origin), ENG Head (receiving) | Executed D01 originating-office `Accept & Close Work Request` via `WorkRequestN03CloseService` (`1,967 ms`); verified duplicate close `403`, receiving-head close blocked (`403`) | Expected 1 N03 terminal receipt + `work-request-completion.pdf` (`954 B`) + audit binding; observed in UI and verified in Linux PG16 CI (`927/927`) | `03-d01-mpdo-closed-n03-all-evidence.png`, `WorkRequestOriginAcceptanceD01Test`, CI `c02` (`150820926036`) | **PASS** | Provisional D01 policy requires municipal confirmation (MDR-04) |
| 12 | Office/employee dashboards | `d0ad7fb3` (Isolated PG16 + Chromium) | MPDO Head, ENG Head, ENG Staff, Sysadmin | Inspected dashboards across 4 roles; verified bracket-stripped greeting (`[UAT0] Elena Reyes` → `Elena`) & office counts | Expected accurate projections & clean greeting; observed `greetingStripsBracketPrefix: true` | `uat0-21-item-receipt.json`, CI `presentation` | **PASS** | Human UAT pending (`0/21`) |
| 13 | Pending/overdue | `d0ad7fb3` (Isolated PG16 + Chromium) | ENG Staff, ENG Head | Seeded legitimate past-due `TAL-2026-000001` (`due_at = -2h`); checked Overdue queue visibility & D04 reminder delivery | Expected visible in ENG Staff overdue queue + reminders delivered to `[3, 4]`; observed `item13StaffOverdueQueueVisible: true` | `uat0-21-item-receipt.json`, `WorkRequestOverdueAndReminderTest` | **PASS** | Overdue escalation/SLA policy requires Talibon decision (MDR-06) |
| 14 | History/audit | `d0ad7fb3` (Isolated PG16 + Chromium + CI) | MPDO Head, Sysadmin | Verified 8 ordered append-only routing events on `TAL-2026-000002`, N03 audit binding, and `/audit` inspection | Expected complete history + audit log; observed 8 ordered events with actor/office/remarks/files + `/audit` OK | `03-d01-mpdo-closed-n03-all-evidence.png`, CI `full` | **PASS** | Human UAT pending (`0/21`) |
| 15 | Notifications/reminders | `d0ad7fb3` (Isolated PG16 + Chromium + CI) | MPDO Head, ENG Head, ENG Staff | Ran real `work-requests:send-due-reminders` twice (Run 1: `2 overdue delivered` to `[3,4]`; Run 2: `0` idempotent); verified 0 leak to MPDO; tested live `10s` polling toasts & unread badges | Expected D04 assignee+head delivery, idempotency, distinct D01 titles; observed `d04StaffReceivedOverdueReminder`, `d04HeadReceivedOverdueReminder`, `d04NoCrossOfficeLeakToMpdo`, `d01SubmitOutputNotificationTitle`, `d01RevisionNotificationTitle` all `true` | `uat0-21-item-receipt.json`, `WorkRequestOverdueAndReminderTest` | **PASS** | Live VPS scheduler remains explicitly disabled (`WORK_REQUEST_REMINDERS_ENABLED=false`) pending Engineer/LGU activation |
| 16 | Reports | `d0ad7fb3` (Isolated PG16 + Chromium) + `4472bf98` (Live 6/6 CSV) | MPDO Head | Opened `/reports?report=completed-work`, verified closed `TAL-2026-000002` listed with formatted PH date (no raw ISO timestamp) + launcher/CommandPalette entry | Expected formatted local dates & shell discoverability; observed `reportsCompletedWorkFormatted: true` | `05-mobile-reports-390px.png`, `uat0-21-item-receipt.json` | **PASS** | Human UAT pending (`0/21`) |
| 17 | Mobile compatibility | `d0ad7fb3` (Isolated PG16 + Chromium `390×844`) | MPDO Head | Inspected `/dashboard`, `/transactions`, `/transactions/2`, `/planning-maps`, `/reports?report=completed-work` at `390×844` | Expected `0` horizontal overflow across all 5 routes; observed `item17MobileZeroOverflow: true` | `05-mobile-reports-390px.png`, `uat0-21-item-receipt.json` | **PASS** | Physical mobile device human check pending (`0/21`) |
| 18 | Desktop compatibility | `d0ad7fb3` (Isolated PG16 + Chromium `1440×900`) | 6 roles | Full multi-role desktop UI walkthrough across all core routes | Expected zero console/page/5xx/429 errors; observed `0` across all 6 roles | `01`–`04` screenshots, `uat0-21-item-receipt.json` | **PASS** | High-DPI 2880×1800 @ 100% OS scaling subjective comfort requires human check |
| 19 | Loading/responsiveness | `d0ad7fb3` (Isolated PG16) + `4472bf98` (Live VPS HTTP/3) | MPDO Head, ENG Head | Measured cold/warm submits (`1,124 ms` / `1,922 ms`), backend create (`406.8 ms`), live DOM (`4,513 ms`), `0` idle `/evidence` fetches, live VPS `84–97 ms` TTFB | Expected responsive UX & zero idle fetch waste; observed all measured without assumed SLA pass | `uat0-21-item-receipt.json`, `live-walkthrough-receipt.json` | **PASS** | Production load/capacity testing not run; municipal target SLA unapproved |
| 20 | Privacy/security | `d0ad7fb3` (Isolated PG16 + Hosted CI) | Budget Head (outsider), ENG Staff, Guest | Verified outsider `403` on `/live`, `/evidence`, `/transactions/{id}`, `/documents/{id}`, MFA gates, 0 Composer advisories, unchanged least-privilege SQL roles & custody guards | Expected zero data leak & zero security regressions; observed `outsiderBudgetDenied403All: true`, `0` advisories, `12/12` Protected PG16 PASS | `uat0-21-item-receipt.json`, CI Run `49032921415` | **PASS** | Municipal data-privacy/retention rules remain LGU-owned (MDR) |
| 21 | User-friendly interface | `d0ad7fb3` (Isolated PG16 + Chromium) | 6 roles | Inspected all PR #90 + D01 UI polish: bare `/transactions` Overview, right-hand evidence consistency, `For Acceptance` validation panel, formatted dates, bracket-stripped greeting, humanized Planning Maps copy | Expected clear, non-confusing UI; observed visually crisp screenshots with zero errors | `01`–`05` screenshots, CI `presentation` | **PARTIAL** | Objective UI fixes verified; subjective usability acceptance is strictly human LGU UAT (`0/21`) |

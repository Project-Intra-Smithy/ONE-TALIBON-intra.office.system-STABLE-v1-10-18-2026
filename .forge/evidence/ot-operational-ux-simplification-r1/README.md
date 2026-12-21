# Operational UX Simplification R1 — Qualification & Evidence Package

- **Mission:** `OT-OPERATIONAL-UX-SIMPLIFICATION-R1`
- **Repository:** `Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026`
- **Branch:** `feat/operational-ux-simplification-r1`
- **Verified Base Main SHA:** `ae1e4a642c8e63726392c0652f37642fe1b65ebc` (tree `b9496bfc1d87377be1398f7223174b9b7058f290`)
- **OperationForge Pin:** `86238cd6eb86aafa9477535014fab3e46a5573c7` (`GLOBAL_SUPERVISED` / `L1_SUPERVISED`)
- **Executor:** Antigravity Alpha — Machine 1

## 1. Scope Delivered (Packages A–G)

- **Package A — Direct Employee Permission & Delegation:** Removed mandatory LGU Office Order / Executive Order paperwork requirements for Calendar municipal publisher and Institutional DMS municipal custodian designations via additive migration `2026_12_19_000001_simplify_operational_delegations_and_work_request_closure.php`, while preserving nullable `authorization_reference` columns, historical references, actor/recipient/scope/timestamp audit logs, and strict role boundaries.
- **Package B — Institutional DMS Shared-Drive Redesign:** Redesigned Managed Files into an intuitive shared drive (`My Office`, `Municipal Files`, `Archive`, plus collapsible `Additional Workspaces`), added concurrency-safe lazy default workspace provisioning on write (`POST /documents/managed/workspaces/{scope}/folders`, `POST /documents/managed/workspaces/{scope}/documents`), file-first Upload with auto-filled titles and progressive disclosure, audited inline Preview (`GET /documents/managed/versions/{version}/preview` for PDF/JPEG/PNG/WebP with SHA-256 verification and masked 404), in-drawer Edit Details (`PUT /documents/managed/documents/{document}`), and direct office/municipal Managers dialog without paperwork.
- **Package C — Simplified Scheduling Calendar:** Replaced bespoke header with canonical `PageHeader`, moved `History` and `Archive` to secondary contextual controls, preserved scope filters across Month/Week/Day/Schedule views, fixed multi-day `selectedDayEvents` filtering, added in-place Municipal Calendar Publisher management for system administrators on `/calendar`, and added 2-column desktop Month + Selected Day Agenda with quick `+ Add` scheduling. `WORK_REQUEST_REMINDERS_ENABLED` remains `false`.
- **Package D, E & F — Work Request Lifecycle, Safe Closure & Shared Workspace Orientation:**
  - Widened ordinary inter-office operational closure (`close`, `submit_output`, `return_for_revision`) to `config('workflow.ordinary_closable_actions')` (14 routine operational labels), keeping executive `'For Approval'`, `'For Signature'`, `null`, and malformed values strictly denied (`403`) for ordinary closure.
  - Added non-status-changing `record_note` (required remarks; zero validation bypass) and originating-office `cancel` (required remarks; `completed_at = null` distinct from completion; updates Calendar projection status to `'cancelled'`).
  - Added dynamic placeholder handling in `TransactionOperationalReportQuery` for variable-length `terminal_statuses` (preventing SQLSTATE `HY093` on `/reports?report=office-workload`).
  - Added authoritative backend `closureStatus` payload in `TransactionLiveQuery` (rendered on initial load and every 4-second live poll) explaining open/closed state, next actor, recommended action, overdue guidance, and exact block reasons (`needs_mark_review`, `needs_output_submission`, `submitter_cannot_self_validate`, `missing_alternate_validator`, `not_validator`, `requires_mayor_approval`, `unstaffed_office`, `missing_department_head`, `n03_unconfigured`).
  - Added staffing & `ADMIN` vs `MUNICIPAL_ADMIN` warnings on Work Request creation, shared `breadcrumbs` support on `PageHeader`, fixed status badge semantic tones, fixed `needs_my_action` badge highlight, and added pagination controls on `/transactions`.

## 2. Database & Persistent Installer Compatibility

- **Additive Migration (#72):** `database/migrations/2026_12_19_000001_simplify_operational_delegations_and_work_request_closure.php` (zero rewrites of deployed migrations; `database/deployment/finalize.sql` and `ops009_verify_close_audit()` untouched).
- **Forward Upgrade Sets Registered (`PersistentInstaller`):** `71 -> 72`, `70 -> 72`, `69 -> 72`, `68 -> 72`.
- **Predecessor Catalog Verification (`SecurityCatalog`):** Verified `71 -> 72` forward upgrade rehearsal on native PostgreSQL 16.15 (`PREDECESSOR_VERIFY_71_PASS`, `POST_UPGRADE_VERIFY_72_PASS`, historical `authorization_reference` rows preserved, new `NULL` references accepted).
- **Security Contract:** Regenerated and verified deterministic match against fresh PG16 (`tests/Manual/persistent-install-rehearsal.py --compare-contract`).

## 3. Sanitized Production Work Request Reconciliation (Read-Only)

Observed read-only on `srv2146360` (2026-12-19, zero production mutations):
- **Total Work Requests:** 9 (`TAL-2026-000001`–`TAL-2026-000009`).
- **Already Closed (4):** `TAL-2026-000001`–`000004` (`For Information`, closed via N03 custody).
- **Open — Resolvable Today (1):** `TAL-2026-000007` (`ADMIN -> MPDO`, `For Information`, `submitted`, overdue since 2026-12-18). MPDO has 1 active `department_head` and 11 active users; resolvable via `Mark for Review` -> `Close Work Request`.
- **Open — Routed to `ADMIN` (`0` department heads) (3):** `TAL-2026-000005` (`MPDO -> ADMIN`, `For Endorsement`, overdue), `TAL-2026-000006` (`MPDO -> ADMIN`, `For Information`, overdue), `TAL-2026-000008` (`MPDO -> ADMIN`, `For Appropriate Action`). Post-release safe remediation: originating office sees explicit `missing_department_head` explanation and withdraws/cancels with reason (re-filing to `MUNICIPAL_ADMIN` if still required).
- **Open — Routed to Unstaffed Office `CSO` (`0` active users) (1):** `TAL-2026-000009` (`LEDIPO -> CSO`, `For Information`). Post-release safe remediation: originating office sees `unstaffed_office` explanation and can record a hold note or withdraw/cancel.
- **Delegations & DMS Tables at Observation Time:** `calendar_authorities=0`, `work_request_validation_delegates=0`, `dms_custodians=0`, `dms_collections=0`, `dms_documents=0`, `shared_documents=11`.

## 4. Verification Evidence Summary

| Check | Scope | Result |
| --- | --- | --- |
| Native PG 16.15 PHPUnit (Transactional) | 14 feature suites (incl. `OperationalUxSimplificationTest` P1-01 & P1-02 regressions) | **PASS** — 74 tests, 1,615 assertions |
| Native PG 16.15 PHPUnit (Real N03 Cross-Session) | `WorkRequestDirectAssignmentAndValidationTest`, `WorkRequestOriginAcceptanceD01Test` | **PASS** — 8 tests, 246 assertions |
| Native PG 16.15 `71 -> 72` Upgrade Rehearsal | Predecessor verify (71), migration #72 apply, post-upgrade verify (72), historical preservation | **PASS** |
| Native PG 16.15 Fresh Security Contract Compare | `persistent-install-rehearsal.py --compare-contract` | **PASS** |
| Frontend TypeScript & Vite Build | `types:check`, `types:preview`, `vite build` | **PASS** |
| Frontend Contract Suite | `npm run test:contracts` (incl. scope-aware DMS audience coverage in `operational-ux-simplification.test.mjs`) | **PASS** — 161 / 161 |
| Presentation & Responsive Playwright Suite | `npm run test:ux` (320/390/768/1024/1440px, focus traps, permissions) | **PASS** — 9 / 9 |
| Authenticated Multi-Role Browser E2E (Package G + R2) | 20 mandatory employee journeys + 4 R2 DMS effective-audience upload/edit/reclassify journeys against isolated PG16 + `kirion_g1b_app` + real TOTP MFA + real isolated N03 custody broker | **PASS** — 0 console/page errors, 0 overflow across 1440/768/390px |
| Code Style & Dependency Audit | `pint --dirty --test`, `composer audit --locked`, `verify-persistent-successor.py --self-test` | **PASS** |

## 5. Corrective Successor (`OT-OPERATIONAL-UX-SIMPLIFICATION-R1-R2`)

Addresses both blocking findings from `@Kirion-Nox` review (`pullrequestreview-6424394919`) on predecessor SHA `d17173c85951d000743c51859716e3e1f5fafe8d`:

- **P1-01 — Unified Calendar Projection Reconciliation:**
  - Added authoritative `CalendarService::expectedTransactionProjectionStatus()` and `CalendarService::terminalTransactionProjectionStatusSql()` (`CASE WHEN transactions.status = 'cancelled' THEN 'cancelled' ELSE 'completed' END`).
  - Updated `WorkRequestCalendarProjectionReconciler::reconcileTransaction()` and `reconcilePending()` to consume the shared mapping so correctly cancelled projections are never re-selected, drifted `'completed'` or missing projections on cancelled requests are repaired to `'cancelled'`, bounded batches progress without starvation, and completed requests remain `'completed'`.
  - Strengthened `OperationalUxSimplificationTest` to require the cancelled projection to exist and added full PG16 convergence/batch-starvation regression coverage.
- **P1-02 — Scope-Aware DMS Effective Audience Presentation:**
  - Added `InstitutionalDmsAccess::describeEffectiveAudience()` and projected `collectionScopeType` + `effectiveAudience` on listed and selected documents in `InstitutionalDmsWorkspaceQuery` without altering backend access policies or historical confidentiality values.
  - Replaced scope-free confidentiality labels in `managedFilesTypes.ts` and `ManagedFilesWorkspace.tsx` with scope-aware effective-audience labels and live access explanations across Upload, Edit Details, Details drawer, list/grid badges, filter dropdown, and sidebar context hint.
  - Verified listing, direct version download, inline preview, and reclassification across departmental and municipal scopes for all four confidentiality values in PG16 PHPUnit and authenticated Playwright browser verification.

## 6. Known Limitations & Boundaries

- Pre-existing Windows-only `WorkRequestRevocationTest` (`documents.download`) limitation remains documented and nonblocking for Linux production; Linux CI qualifies the full suite.
- Cycle 4 (DRRAS), Internal Audit / Jocelyn Baron enrollment, and `WORK_REQUEST_REMINDERS_ENABLED=true` remain explicitly deferred / inactive.
- No production deployment, database mutation, or protected-branch merge was executed; independent review by `@Kirion-Nox` and final acceptance by Engineer Kirch are required before integration.

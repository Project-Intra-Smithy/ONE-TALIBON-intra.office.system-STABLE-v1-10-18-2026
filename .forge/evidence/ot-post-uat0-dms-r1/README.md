# KIRION Forge Evidence Receipt — `OT-POST-UAT0-DMS-R1`

**Mission:** `OT-POST-UAT0-DMS-R1` (Cycle 3 — Standalone Institutional DMS & Managed Files)  
**Technical Authority:** Engineer Kirch Ivan Balite  
**Maintainer:** Kirch-Nairu (291564617)  
**Executor:** Antigravity Beta — Machine 2 (`DESKTOP-0K1J2JN`, Windows NT 10.0.26300.0)  
**OperationForge Pin:** `86238cd6eb86aafa9477535014fab3e46a5573c7` (`GLOBAL_SUPERVISED / L1_SUPERVISED`)  
**Governing Hub #203 Records:** `#issuecomment-7721758574` (Cycle 3 release), `#issuecomment-7721699693` (synchronized START), `#issuecomment-7720336327` (shared-source ownership contract)  
**Executable Base:** `e7cb30ca5e326dd2421291ce2e9d1b95aeaf5216` (tree `c87db3d226cfd15504f4ca2d5796871999e778e3`)  
**Branch:** `feat/post-uat0-dms-r1`

---

## 1. Adopted Scope Delivered (Rule F + AR-04/05/08/09/10)

- **Standalone Institutional Custody:** Separate private storage disk (`institutional_documents` -> `storage/app/institutional-documents`) and 6 dedicated PostgreSQL tables (`dms_collections`, `dms_custodians`, `dms_folders`, `dms_documents`, `dms_document_versions`, `dms_storage_operations`) in additive migration `2026_12_15_020001_create_institutional_dms_tables.php`. Existing `documents`, `document_links`, `transactions`, `correspondence_records`, `calendar_events`, and `legacy_custody` schemas are **unchanged**.
- **Managed Files Workspace (`Document Center` -> `?mode=managed`):** Integrated cleanly alongside preserved `Records Register` (`?mode=records`) and `Attached Files` (`?mode=files`) with zero edits to `AppLayout.tsx` (owned by Alpha). Includes institutional collections sidebar, nested folder browser, accessible breadcrumb navigation, list/grid toggle, search & metadata filters, document inspector with immutable versions ledger & audit history, and custodian management modal.
- **Folder Hierarchy & Concurrency Safety:** PostgreSQL trigger `dms_folders_hierarchy_guard` + collection-level ordered `FOR UPDATE` locking enforce same-collection boundaries, cycle prevention, active sibling uniqueness, and subtree depth recomputation (max depth 12).
- **Immutable Versions & Write-Ahead Storage Recovery:** PostgreSQL trigger `dms_document_versions_immutable_guard` blocks all `UPDATE`/`DELETE`; `InstitutionalDmsStorageService` validates extensions, MIME, magic bytes, and SHA-256 checksums, journals every write in `dms_storage_operations`, rolls back failed writes automatically, and provides `recoverStagedOperations()` to clean orphaned uncommitted bytes without touching committed versions.
- **Reversible Archive/Restore & Institutional Continuity:** Zero permanent delete privileges for `kirion_g1b_app`; `InstitutionalDmsCustodianLifecycle` automatically and permanently revokes active custodian grants on transfer, separation, employment ineligibility, unlinking, account deactivation/suspension, or office deactivation while keeping institutional collections/folders/documents/versions intact under institutional ownership.
- **Non-Destructive Feature Reversal:** `config/institutional_dms.php` (`INSTITUTIONAL_DMS_ENABLED=false`) halts mutations fail-closed (`HTTP 503`) while preserving all read views, version downloads, Records Register, and Attached Files.

---

## 2. Historical Issue #136 Donor Assessment

| Donor | Verified SHA | Disposition & Rationale |
|---|---|---|
| Writer 01 — Document Center UX | `ab6cf5cec5deb06503e91ba953edfcb48e3e7ddf` | **Assessed / Superseded by current TCDS v2 UI.** Pre-TCDS v2 Records+Files patterns already evolved into current `Documents/Index.tsx` & `DocumentArchive.tsx`. Preserved current `Records Register` and `Attached Files` intact and added `Managed Files` mode using current TCDS v2 primitives. |
| Writer 02 — Safe Ingestion & Revision Ledger | `956f1ce2d6801043a2580cc94ca06c0623055c4f` | **Design patterns selectively applied (no blind cherry-pick).** Donor targeted `documents`/`document_links` (protected transaction evidence); its content-inspection, SHA-256 verification, immutable version ledger, and failed-write rollback patterns were cleanly implemented inside standalone `InstitutionalDmsStorageService` and `dms_document_versions`. |
| Writer 03 — Correspondence Records Custody | `dd7f7ca28d61d64485a9c99dbffd7bc0fba2f21e` | **Not imported (out of scope / policy held).** Dormant correspondence dispatch/receipt foundation gated by municipal policy #83; excluded per Hub #203 Rule F boundary. |

---

## 3. DRRAS #93 & Data Manager MPDC Classification Reconciliation

- Separate optional metadata columns in `dms_documents` reconcile without activating unapproved municipal policies:
  - **Document Type (`document_type_code`):** Optional 25-code DRRAS catalog (`LET`..`OTH`), distinct from attachment type and confidentiality.
  - **Functional Records Classification (`functional_classification_code`):** Optional 7-code MPDC index (`ADM`, `PLN`, `ZON`, `LED`, `DAT`, `DEV`, `GOV`) plus searchable `thematic_tags` (`jsonb`).
  - **Confidentiality (`confidentiality`):** Existing 4-level access boundary (`public`, `internal`, `restricted`, `confidential`); restricted/confidential items limited strictly to owning collection's active department head or designated custodian (no `system_admin` bypass).
  - **Reference Identity (`external_reference`):** Optional retained external issuance reference; no invented municipal numbering, signing, routing, disposition, or retention engine activated. Restricted-UAT correspondence guard preserved untouched.

---

## 4. Shared-File Ownership & Collision Inventory (Per Hub #203 `#7720336327`)

- **Alpha-owned surfaces untouched:** Zero edits to `TransactionController`, `TransactionLiveController`, `TransactionPolicy`, `TransactionWorkflowService`, `config/workflow.php`, `config/work_requests.php`, `resources/js/layouts/AppLayout.tsx`, or any Work Requests frontend/test files.
- **Isolated additive shared-file deltas (explicitly inventoried for Maintainer sequential integration):**
  - `routes/web.php`: isolated additive `Route::prefix('documents/managed')` group only.
  - `app/Providers/AppServiceProvider.php`: single additive `InstitutionalDmsCustodianLifecycle::register();` call in `boot()`.
  - `config/filesystems.php`: additive private disk `institutional_documents`.
  - Branch-local persistent deployment files (reconcile against combined main after Cycle 2 integration): `app/Deployment/PersistentInstaller.php`, `app/Deployment/PersistentSecurity.php`, `app/Deployment/SecurityCatalog.php`, `database/deployment/finalize.sql`, `database/deployment/security-contract.json`, `database/deployment/security-contract/*.json`, `scripts/ci/verify-persistent-successor.py`.
- **Reserved migration timestamp:** `database/migrations/2026_12_15_020001_create_institutional_dms_tables.php` (inside Beta's reserved `2026_12_15_02xxxx` window).

---

## 5. Local Machine 2 Verification Evidence (Windows 11 + Isolated PG16.16 `127.0.0.1:55432`)

- **PHP Lint (changed/added PHP files):** `PASS` (`exit 0`)
- **Laravel Pint (`--test` on all changed/added PHP files):** `PASS` (`exit 0`)
- **TypeScript (`npm.cmd run types:check` on Node `v26.15.0` / npm `11.21.3`):** `PASS` (`exit 0`)
- **Production Vite Build (`npm.cmd run build`):** `PASS` (`exit 0`, `2373 modules transformed`)
- **Frontend Contracts (`npm.cmd run test:contracts`):** `153 / 153 PASS` (`exit 0`, includes 4 `institutional-dms-workspace.test.mjs` cases)
- **CI Bounded-Path Verifier (`python scripts/ci/verify-persistent-successor.py` + `--self-test`):** `PASS` (`exit 0` / `exit 0`)
- **Independent PG16 Security Contract Comparison (`persistent-install-rehearsal.py --compare-contract`):** `PASS` (`exit 0`, `29` sections, `11,232` effective column ACL entries matched; zero schema or ACL changes in corrective round)
- **Isolated PG16.16 Backend Suites (`127.0.0.1:55432`, `talibon_portal_test`, 70 migrations, 9 managed roles):**
  - `InstitutionalDmsTest`: `9 / 9 PASS` (`176` assertions, `exit 0`), including discriminating `NX-99-01` failed-cleanup non-terminal state + retryable recovery proof and `NX-99-02` two-connection PostgreSQL 16 advisory-lock + crash-recovery + stale-commit-fence proof.
  - Combined `InstitutionalDmsTest` + `CalendarWorkspaceTest` + `CalendarManualEventCrudTest` + `WorkRequestPresentationTest` + `RecordsSearchTest` + `Bh2FastRenderHardeningTest`: `49 / 49 PASS` (`1,221` assertions, `exit 0`; `documents.records` = `17` queries `<= 18`).
  - Baseline Windows Custody Comparison (`CoreDocumentAttachmentsTest` + `DocumentAccessPrecedenceTest`): `31 / 39 PASS`, same `8` baseline Windows multi-file download 404 failures (`exit 1`) preserved without waiver or safeguard weakening.
- **Authenticated Local Browser QA (Playwright `channel: 'chrome'`, `http://127.0.0.1:8088`):**
  - **Standard Employee (`employee@talibon.demo`):** `PASS` (`exit 0`) — preserved `Records Register` (`HTTP 200`), `Attached Files` (`HTTP 200`), `Managed Files` (`HTTP 200`), nested folders, Grid view (`aria-pressed="true"`), Document Detail modal (`Immutable Versions (1)`, `Audit History`), verified SHA-256 download (`HTTP 200`, `X-Content-SHA256`), mobile `375x812` zero overflow, `0` failed Vite assets, `0` page errors.
  - **Privileged Department Head (`planning@talibon.demo`, `department_head` with real TOTP MFA challenge):** `PASS` (`exit 0`) — caught and fixed a real `QueryException` (`employees.last_name` -> `employees.full_name`) in `InstitutionalDmsAccess.php`; verified end-to-end UI mutations: create departmental collection, create nested folders with breadcrumbs, upload synthetic PDF v1, open detail modal, append immutable v2 (`Immutable Versions (2)`), verify both v1 and v2 downloads return `HTTP 200` with distinct `X-Content-SHA256` headers, reversibly archive document (hidden from active view), toggle `Archived` filter, restore document back to active state, mobile `375x812` zero overflow, `0` failed Vite assets, `0` page errors.
- **Known Machine 2 Local Limitations (Hosted Linux/POSIX PG16 Authoritative):**
  - Node `v26.15.0` / npm `11.21.3` differ from `.nvmrc` (`22.16.0`) / `npm@10.9.2`.
  - Bundled Playwright Chromium v1193 extraction stalled on Windows; system Chrome channel used locally.
  - Local Windows `persistent-install-rehearsal.py --target-defaults` hit `Tampered, missing or unexpected package content` at line 344 (`verified-install.py`); full Linux/POSIX persistent fresh/upgrade and custody qualification runs on hosted GitHub Actions Ubuntu 24.04 PG16 against the exact pushed candidate SHA.

---

## 6. Corrective Handoff Resolution (`PR #99 #issuecomment-7724584500` / Review `6344940046`)

- **`NX-99-01` (Truthful non-terminal cleanup failure state & retryable reconciliation):** Rewrote `InstitutionalDmsStorageService::rollbackStagedOperation()` and `recoverStagedOperations()` around verified `verifyAndDeleteUncommittedBytes()`. Any inspection exception, `delete()` returning `false`, `delete()` exception, or post-delete residual file keeps `dms_storage_operations.status = 'staged'` with `finalized_at = null`, writes an explicit `cleanup_failed: <state>: <error>` reason, records a `dms.storage.cleanup_failed` (`outcome = 'failed'`) audit entry, and leaves the operation retryable. Terminal `'rolled_back'` / `'recovered'` transitions occur only after disk absence/deletion is confirmed; committed immutable version paths reconcile to `'committed'` without ever deleting bytes. Proven by `test_failed_storage_cleanup_preserves_non_terminal_staged_state_and_allows_retryable_recovery`.
- **`NX-99-02` (Concurrent storage write, version finalization & reconciliation synchronization):** Added deterministic per-operation PostgreSQL session advisory locking (`pg_try_advisory_lock` in `stageUpload()` released in `finally` via `releaseStageLock()`, paired with `pg_try_advisory_xact_lock` + `FOR UPDATE SKIP LOCKED` in `recoverStagedOperations()`) and transactional pre-commit verification (`assertStagedReadyForCommit()` inside `createDocument()` / `addVersion()` DB transactions). Proven across two independent PostgreSQL 16 backend connections in `test_concurrent_storage_staging_version_finalization_and_reconciliation_synchronization` (active write skip, peer session lock contention, peer crash disconnect -> automatic PG lock release -> safe orphan cleanup, stale-commit rejection against recovered operations, and v1/v2/v3 immutable byte/SHA-256 preservation).
- **Privileged Workspace Render Defect Found During Privileged Browser QA:** Fixed `InstitutionalDmsAccess::eligibleDepartmentCandidates()` and `eligibleMunicipalCandidates()` ordering from nonexistent `employees.last_name`/`first_name` to canonical `employees.full_name`, covered by both `InstitutionalDmsTest` (`department_head` and `system_admin` `/documents?mode=managed` assertions) and real TOTP-authenticated `department_head` Playwright Chrome mutation QA.

---

## 7. Hosted Exact-Candidate Linux/POSIX PG16 Qualification

Hosted GitHub Actions runs (`functional-completion-pg16.yml`, `tcds-phase-a-presentation.yml`, `persistent-install-pg16.yml`) execute on the frozen PR candidate head SHA on `feat/post-uat0-dms-r1` and are reported with exact Run IDs in the PR handoff receipt.

---

## 8. Alpha Consolidated Reconciliation Onto Integrated Cycle 2 `main` (`5b43db63ba766f36c4fc6344daf00d5b82a55e61`)

- **Authority:** Engineer Kirch Ivan Balite — [engineering-hub#203#issuecomment-7814511014](https://github.com/Project-Intra-Smithy/engineering-hub/issues/203#issuecomment-7814511014) (continuing `#7783846841`, OperationForge `GLOBAL_SUPERVISED`/`L1_SUPERVISED` pin `86238cd6eb86aafa9477535014fab3e46a5573c7`, Ponytail Full).
- **Executor:** Antigravity Alpha (Machine 1); Beta remains offline; prior candidate `243286b1bf6e764cd94a02dbc784eb572bef577b` (`NX-99-01`, `NX-99-02`, privileged workspace fix) preserved non-destructively as merge parent #1.
- **Reconciled Shared-Source Surface (`243286b1` + `5b43db63`):**
  - `app/Deployment/PersistentInstaller.php`: retained `REGISTERED_FORWARD_MIGRATION_SETS` covering all three registered forward upgrade paths (`70->71` from Cycle 2 `5b43db63`, `69->71` directly from live production `60295834`, and `68->71` from pre-Calendar `97b9bcdb`).
  - `app/Deployment/SecurityCatalog.php`: combined `isCalendarAdditiveRow`, `isWorkRequestAdditiveRow`, and `isInstitutionalDmsAdditiveRow` in `predecessorContract($pendingMigrations)`, gating `PREDECESSOR_OPS009_CLOSE_AUDIT_DEF` routine replacement on `$stripWorkRequests` so `70->71` retains Cycle 2's `ops009_verify_close_audit()` while `69->71` and `68->71` match pre-Cycle-2 `ops009_verify_close_audit()`. Verified exact row-by-row parity against committed contracts at `5b43db63`, `60295834`, and `97b9bcdb` (`PASS 70->71`, `PASS 69->71`, `PASS 68->71`).
  - `app/Providers/AppServiceProvider.php`: retained `CalendarAuthorityLifecycle::register()`, `InstitutionalDmsCustodianLifecycle::register()`, and `WorkRequestValidationDelegateLifecycle::register()`.
  - `database/deployment/finalize.sql`: combined all `dms_*` least-privilege grants/assertions and Work Requests `work_request_validation_delegates` / `transactions` / `ops009_verify_close_audit()` grants/assertions.
  - `database/deployment/security-contract.json` & `database/deployment/security-contract/*`: canonically regenerated against qualified PostgreSQL `16.15` (`--record-contract`, preserving `runtime_profiles`) and independently verified (`--compare-contract`: `Canonical policy contract derived: 2 checks`).
  - `tests/Feature/LegacyCustodyFoundationTest.php`: updated foundation inventory to exact 71 migrations (`2026_12_15_000001`, `2026_12_15_010001`, `2026_12_15_020001`).
  - `routes/web.php`: clean auto-merge preserving both Work Requests validation delegate routes and Institutional DMS routes.
  - `composer.lock` & `scripts/ci/verify-persistent-successor.py`: refreshed `guzzlehttp/guzzle` (`8.7.0 => 8.8.1`) and `guzzlehttp/psr7` (`3.6.1 => 3.7.0`) — both already in `AUTHORIZED_COMPOSER_SECURITY_PACKAGES`, 0 removals — to clear newly disclosed high-severity advisory `PKSA-m2sm-vwsc-j9wy` / `GHSA-jxpx-53gf-mvvw` (`2026-12-17`); anchored `MAIN_PR98`, `MAIN_PR102`, and `MAIN_PR100` (`5b43db63`) in `verify-persistent-successor.py`.
- **Local Machine 1 Verification on Reconciled Tree (PG `16.15`, PHP `8.4.25`):**
  - `composer validate --strict --no-check-publish`, `composer audit --locked`, `composer audit --locked --no-dev`: `PASS` (`0` advisories); `php scripts/ci/dependency-security-regressions.php`: `14/14 PASS`.
  - `php vendor/bin/pint --test` (all changed PHP files): `PASS`.
  - `python tests/Manual/persistent-install-rehearsal.py --compare-contract --pg-bin "C:\Program Files\PostgreSQL\16\bin"`: `PASS (2 checks)`.
  - `SecurityCatalog::predecessorContract()` parity check against `5b43db63` (`70->71`), `60295834` (`69->71`), and `97b9bcdb` (`68->71`): `3/3 PASS`.
  - `npm run types:check`, `npm run types:preview`, `npm run test:contracts` (`156/156 pass`), `npm run test:ux` (`9/9 pass`, Playwright Chromium `320px`–`1440px`), `npm run build` (`2.03s`): all `PASS`.
  - Native PG16.15 isolated cluster (`71` migrations + G1B/G2/N03 G2A/G2B/K2/G3-G5 roles + 5 OPS009 migrations):
    - `InstitutionalDmsTest` + `MayorAccountLifecycleTest` + `OfficeDirectoryCatalogTest` + `Phase1OrganizationRoutingTest` + `PermanentIamLifecycleTest` + `CalendarManualEventCrudTest`: **`OK (69 tests, 1675 assertions)`**.
    - `tests/Feature/WorkRequests`: `34/35 pass`; 1 expected Windows baseline `documents.download` failure (`WorkRequestRevocationTest::test_retained_session_cannot_read_or_mutate_work_request_or_download_evidence_after_separation`, line 305) — verified on Linux/POSIX hosted CI.
- **Exact-Head Hosted Linux/POSIX Qualification:** Reported on PR #99 handoff comment with exact Commit SHA, Tree SHA, and GitHub Actions Run IDs (`functional-completion-pg16.yml`, `tcds-phase-a-presentation.yml`, `persistent-install-pg16.yml`).

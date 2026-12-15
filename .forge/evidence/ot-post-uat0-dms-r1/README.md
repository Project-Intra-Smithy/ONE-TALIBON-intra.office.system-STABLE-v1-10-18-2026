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

- **PHP Lint (19 files):** `PASS` (`exit 0`)
- **Laravel Pint (`--test` on all 23 new/changed PHP files):** `PASS` (`exit 0`)
- **TypeScript (`npm.cmd run types:check` on Node `v26.15.0` / npm `11.21.3`):** `PASS` (`exit 0`)
- **Production Vite Build (`npm.cmd run build`):** `PASS` (`exit 0`, `2373 modules transformed`)
- **Frontend Contracts (`npm.cmd run test:contracts`):** `153 / 153 PASS` (`exit 0`, includes 4 new `institutional-dms-workspace.test.mjs` cases)
- **CI Bounded-Path Verifier (`python scripts/ci/verify-persistent-successor.py` + `--self-test`):** `PASS` (`exit 0` / `exit 0`)
- **Independent PG16 Security Contract Comparison (`persistent-install-rehearsal.py --compare-contract`):** `PASS` (`exit 0`, `29` sections, `11,232` effective column ACL entries matched)
- **Isolated PG16.16 Backend Suites (`127.0.0.1:55432`, `talibon_portal_test`, 70 migrations, 9 managed roles):**
  - `InstitutionalDmsTest`: `7 / 7 PASS` (`107` assertions, `exit 0`)
  - Combined `InstitutionalDmsTest` + `CalendarWorkspaceTest` + `CalendarManualEventCrudTest` + `WorkRequestPresentationTest` + `RecordsSearchTest`: `45 / 45 PASS` (`1,140` assertions, `exit 0`)
  - Baseline Windows Custody Comparison (`CoreDocumentAttachmentsTest` + `DocumentAccessPrecedenceTest`): `31 / 39 PASS`, same `8` baseline Windows multi-file download 404 failures (`exit 1`) preserved without waiver or safeguard weakening.
- **Authenticated Local Browser QA (Playwright `channel: 'chrome'`, `employee@talibon.demo`, `http://127.0.0.1:8088`):** `PASS` (`exit 0`)
  - Preserved `Records Register` (`HTTP 200`) and `Attached Files` (`HTTP 200`).
  - `Managed Files` (`HTTP 200`): navigated nested folders (`Office Institutional Custody > 2026 Issuances > Planning Briefs`), toggled Grid view (`aria-pressed="true"`), opened Document Detail dialog (`Immutable Versions (1)`, `Audit History`), verified SHA-256 download (`HTTP 200`, `X-Content-SHA256`), mobile `375x812` zero horizontal overflow, `0` failed Vite assets, `0` page errors.
- **Known Machine 2 Local Limitations (Hosted Linux/POSIX PG16 Authoritative):**
  - Node `v26.15.0` / npm `11.21.3` differ from `.nvmrc` (`22.16.0`) / `npm@10.9.2`.
  - Bundled Playwright Chromium v1193 extraction stalled on Windows; system Chrome channel used locally.
  - Local Windows `persistent-install-rehearsal.py --target-defaults` hit `Tampered, missing or unexpected package content` at line 344 (`verified-install.py`); full Linux/POSIX persistent fresh/upgrade and custody qualification runs on hosted GitHub Actions Ubuntu 24.04 PG16 against the exact pushed candidate SHA.

---

## 6. Hosted Exact-Candidate Linux/POSIX PG16 Qualification

Hosted GitHub Actions runs (`functional-completion-pg16.yml`, `tcds-phase-a-presentation.yml`, `persistent-install-pg16.yml`) execute on the frozen draft PR candidate head SHA on `feat/post-uat0-dms-r1` and are reported with exact Run IDs in the PR handoff receipt.

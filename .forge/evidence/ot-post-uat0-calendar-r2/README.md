# OT-POST-UAT0-CALENDAR-R1 — Corrective R2 & History/Archive Evidence Bundle

- **Mission:** `OT-POST-UAT0-CALENDAR-R1` — Corrective R2 + History & Archive Addendum
- **Governing Records:**
  - Corrective R2 Directive: https://github.com/Project-Intra-Smithy/engineering-hub/issues/203#issuecomment-7714983112
  - History & Archive Addendum: https://github.com/Project-Intra-Smithy/engineering-hub/issues/203#issuecomment-7715018575
  - Synchronized START: https://github.com/Project-Intra-Smithy/engineering-hub/issues/203#issuecomment-7712876854
  - Jane R1 Findings (`J-CAL-01..03`): https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/92#pullrequestreview-6340053866
  - Nox R1 Findings (`NX-CAL-01..04`): https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/92#pullrequestreview-6340078583
- **Candidate PR:** Draft PR #92 (`feat/post-uat0-calendar-management-r1`) — https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/92
- **Exact R2 Candidate HEAD SHA:** `7547c28ec7932256a4e054bf59bc5259d8bad54a`
- **Exact R2 Tree SHA:** `feb24f57028976e85816547ab14e9304c25756a4`
- **Preserved R1 Predecessor SHA:** `945708211eb7f5d47d6157c823e63b45fb8270b9` (additive commit; zero force-push)
- **Protected `main` Anchor (untouched):** `97b9bcdbabcc2a961211b6b140faf370667ef943` (tree `003f71d222588fa0cff8ecf41fefdd0b1c9903e1`)
- **Governance:** `OperationForge GLOBAL_SUPERVISED` (`L1_SUPERVISED`) @ `86238cd6eb86aafa9477535014fab3e46a5573c7` + `Ponytail full`. No merge, no deployment, no production mutations, no fabricated LGU appointments.

## 1. Exact Hosted CI Qualification on `7547c28ec7932256a4e054bf59bc5259d8bad54a`

| Workflow | Run ID | Outcome | Exact Observed Results |
| --- | --- | --- | --- |
| **Functional completion - Protected PG16** | [49406009787](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49406009787) | **12/12 PASS** | `Traceability Core full`: `OK (938 tests, 13488 assertions)`; `g2a-roles`, `roles`, `broker`, `browser`, `focused`, `c01`, `c02`, `iam/p0/task-cross-session`, `aggregate gate` all PASS; `verify-persistent-successor.py` PASS; Pint PASS; `0` Composer advisories. |
| **TCDS Phase A presentation evidence** | [49406009592](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49406009592) | **2/2 PASS** | `canonical-runtime` PASS; `presentation` PASS (`tsc --noEmit`, `vite build`, frontend contract + UX suites + browser evidence). |
| **Persistent installation - PG16 fresh and upgrade** | [49405996415](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49405996415) | **PASS** | Ubuntu 24.04 PG 16.16 (`server_version_num=160016`): `548/548` fresh + 54-migration preserved-data upgrade checks PASS + `2/2` independent security contract derivation match (`matches: true`). |

## 2. Persistent Installer & Database Integrity Receipts (`J-CAL-01`, `NX-CAL-02`)

- **Hosted Fresh + 54-Migration Upgrade Receipt (PG 16.16, 548/548 checks):** [`installer/hosted-persistent-rehearsal.json`](installer/hosted-persistent-rehearsal.json)
- **Hosted Independent Security Contract Match (`matches: true`):** [`installer/hosted-contract-comparison.json`](installer/hosted-contract-comparison.json)
- **Registered-Installation Forward Successor Upgrade Receipt (`97b9bcdb` 68-mig → `7547c28e` 69-mig, PG 16.15):** [`installer/registered-successor-upgrade.json`](installer/registered-successor-upgrade.json)
  - Proves refusal without explicit `registered_successor_upgrade: true` (`refused_without_explicit_upgrade_flag: true`).
  - Proves forward upgrade with `registered_successor_upgrade: true`: `installation_id` preserved (`450735ca-6ce6-4cee-9cec-c8d180b8c686`), single registry row updated to `7547c28e`, `migration_count` advanced `68 → 69`, pre-upgrade user + calendar event preserved intact with `revision = 1` and `archived_at = NULL`, exact `SecurityCatalog::verify()` PASS, and idempotent R2 rerun PASS.
  - Proves least-privilege `kirion_g1b_app` privileges on `public.calendar_authorities`: `SELECT=t, INSERT=t, DELETE=f, TRUNCATE=f, UPDATE(revoked_at)=t, UPDATE(user_id)=f, UPDATE(authorization_reference)=f`.

## 3. Authenticated Desktop & Mobile Browser Receipts (`7547c28e` under `kirion_g1b_app` + `finalize.sql`)

Executed against isolated PG 16.15 with `finalize.sql` least-privilege `kirion_g1b_app`, real MFA TOTP challenge login, `1440×900` desktop + `390×844` mobile viewports, `0` console/page/HTTP/5xx/overflow errors (`R2_BROWSER_QA_PASS: admin_global_assign + 4_views_cancelled + history_archive_restore + delegation + mobile + privacy + 0_errors`):

| Screenshot | Verified User Journey |
| --- | --- |
| [`calendar-r2-admin-global-assignment.png`](screenshots/calendar-r2-admin-global-assignment.png) | System Administration (`#calendar-management`): synthetic System Admin assigns global publisher under documented LGU authorization reference (`EO-2026-14 / Office Order No. 08`), displays active status + attribution + Revoke control. |
| [`calendar-r2-desktop-month-cancelled.png`](screenshots/calendar-r2-desktop-month-cancelled.png) | Desktop Month view (`1440×900`): unmistakable unclipped `CANCELLED` badge + rose styling + strike-through title alongside active scheduled & generated events. |
| [`calendar-r2-desktop-week-cancelled.png`](screenshots/calendar-r2-desktop-week-cancelled.png) | Desktop Week view: `CANCELLED` badge + muted rose styling + strike-through title + History/Archive tabs with counts. |
| [`calendar-r2-desktop-day-cancelled.png`](screenshots/calendar-r2-desktop-day-cancelled.png) | Desktop Day view: cancelled card distinction + timed/all-day separation + 3 independent scope filters. |
| [`calendar-r2-desktop-schedule-cancelled.png`](screenshots/calendar-r2-desktop-schedule-cancelled.png) | Desktop Schedule view: cancelled card distinction + scope badges + Manage Access / New Event controls. |
| [`calendar-r2-desktop-history.png`](screenshots/calendar-r2-desktop-history.png) | Desktop History tab: automatic past-event discovery (`SCHEDULED` + `PAST` badges — never falsely marked completed) + cancelled manual events + search & date-range filter + scoped Archive button. |
| [`calendar-r2-desktop-archive.png`](screenshots/calendar-r2-desktop-archive.png) | Desktop Archive tab: archived manual event isolated outside active Calendar views with `SCHEDULED` + `ARCHIVED` badges, timestamp, and reversible Restore button. |
| [`calendar-r2-mobile-day.png`](screenshots/calendar-r2-mobile-day.png) | Mobile Day view (`390×844`, delegated staff session): responsive Calendar/History/Archive tabs, 4 view toggles, 3 scope filters, personal event isolation verified (head's private event hidden), zero horizontal overflow. |
| [`calendar-r2-mobile-history.png`](screenshots/calendar-r2-mobile-history.png) | Mobile History tab (`390×844`): past and cancelled records, search/date-range controls, responsive single-column layout. |

## 4. Finding Dispositions Summary

- **`J-CAL-01` & `NX-CAL-02` (Persistent Installer & Catalog Security):** Reconciled `2026_12_15_000001_create_calendar_authorities_table.php` (`restrictOnDelete`, `NOT NULL` grantor, CHECK constraints, partial active unique index, column-scoped PG16 grants), `database/deployment/finalize.sql`, `database/deployment/security-contract.json` + shards, and explicit forward-upgrade support in `PersistentInstaller.php`/`PersistentSecurity.php`. Verified by hosted `persistent-install-pg16.yml` Run `49405996415` (`548/548` + `2/2`) and local registered 68→69 forward upgrade proof (`8/8` assertions).
- **`J-CAL-02` (Cancellation Presentation):** Consistent `data-event-status="cancelled"`, rose muted styling, `Cancelled` badge, and strike-through title across Month (desktop+mobile), Week, Day, Schedule, Details, and History views without deleting records.
- **`J-CAL-03` & `NX-CAL-03` (Concurrency & Authority Lifecycle):** Mandatory `revision` (`required|integer|min:1`) + `DB::transaction` + `lockForUpdate()` on edit/cancel/archive/restore with `409` / Inertia conflict banner + Reload Latest action; deterministic `422` duplicate grant / `409` double revoke; permanent lifecycle revocation via `CalendarAuthorityLifecycle` on employee transfer, separation, inactive status, user suspension, or department deactivation so reinstatement never auto-restores prior designations.
- **`NX-CAL-01` (Simplified Global & Departmental Assignment):** Removed `mayor_approver` designation authority; global publisher custody integrated into System Administration (`#calendar-management`) requiring documented LGU authorization reference (`>= 3` chars), without granting admins auto-publish rights; department heads manage own office automatically and delegate strictly within same office (`CalendarAuthorityDialog.tsx`) without onward delegation; personal calendar remains strictly owner-only.
- **`NX-CAL-04` (Published Accessible Evidence):** All sanitized receipts and 9 desktop/mobile screenshots published here on `evidence/ot-persistent-r4-d55228cb`.
- **History & Archive Addendum:** Unified `Calendar / History / Archive` tabs across Global, Departmental, and Personal calendars; automatic Manila-date past-event discovery preserving original status; reversible `POST /calendar/events/{event}/archive` and `POST /calendar/events/{event}/restore` gated by scope management authority + mandatory revision; archived records excluded from active Calendar views and serialized payloads; search and Manila date-range filters; all 6 generated projection families remain historically discoverable and immutable through Calendar; non-destructive reversal via `CALENDAR_MANUAL_MANAGEMENT_ENABLED=false` preserves all records.

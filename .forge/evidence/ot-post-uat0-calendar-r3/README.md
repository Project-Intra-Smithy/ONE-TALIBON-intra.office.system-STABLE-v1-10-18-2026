# OT-POST-UAT0-CALENDAR-R1 — Corrective R3 Bounded Residual Evidence Bundle

- **Mission:** `OT-POST-UAT0-CALENDAR-R1` — Corrective R3 (Strictly Bounded Residual Closure)
- **Governing Records:**
  - R3 Residual Directive: https://github.com/Project-Intra-Smithy/engineering-hub/issues/203#issuecomment-7717058076
  - Jane R2 Formal Review (`J-CAL-01`, `J-CAL-03`, `J-CAL-R2-04`): https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/92#pullrequestreview-6341305470
  - Nox R2 Formal Review (`NX-CAL-02`, `NX-CAL-03`): https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/92#pullrequestreview-6341293716
  - Preserved R2 Evidence Bundle (`5a2edd3da99dd439f54ef05c7ab73f21a20eb4f2`): [../ot-post-uat0-calendar-r2/README.md](../ot-post-uat0-calendar-r2/README.md)
- **Candidate PR:** Draft PR #92 (`feat/post-uat0-calendar-management-r1`) — https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/92
- **Exact R3 Candidate HEAD SHA:** `d1c3f466872741025fe9d09ad84120a7bbdd314a`
- **Exact R3 Tree SHA:** `b8eb6aaa9d5dda0458c3ce4f1a8a4b69c3ea3c54`
- **Preserved R2 Predecessor SHA:** `7547c28ec7932256a4e054bf59bc5259d8bad54a` (additive commits `6948d07a` → `d1c3f466`; zero force-push)
- **Protected `main` Anchor (untouched):** `97b9bcdbabcc2a961211b6b140faf370667ef943`
- **Governance:** `OperationForge GLOBAL_SUPERVISED` (`L1_SUPERVISED`) @ `86238cd6eb86aafa9477535014fab3e46a5573c7` + `Ponytail full`. No merge, no deployment, no production mutations.

## 1. Exact Hosted CI Qualification on `d1c3f466872741025fe9d09ad84120a7bbdd314a` (15/15 Jobs PASS)

| Workflow | Run ID | Outcome | Exact Observed Results |
| --- | --- | --- | --- |
| **Functional completion - Protected PG16** | [49421711185](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49421711185) | **12/12 PASS** | `Traceability Core full`: `OK (941 tests, 13589 assertions)`; `browser`, `focused`, `broker`, `g2a-roles`, `roles`, `c01`, `c02`, `iam/p0/task-cross-session`, `aggregate gate` PASS; `verify-persistent-successor.py` + Pint + `0` Composer advisories PASS. |
| **TCDS Phase A presentation evidence** | [49421711236](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49421711236) | **2/2 PASS** | `canonical-runtime` PASS; `presentation` PASS (`tsc --noEmit`, `vite build`, `149/149` contracts, `9/9` UX browser suite, `10/10` AJ Home/Auth). |
| **Persistent installation - PG16 fresh and upgrade** | [49421713153](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49421713153) | **PASS** | Ubuntu 24.04 PG 16.16 (`server_version_num=160016`): `548/548` fresh + 54-migration preserved-data upgrade checks PASS + `2/2` independent security contract match (`matches: true`, `canonical_sha256: 6e6e74146cf9c0f2641b63e0b3ba4ef280ccadeb5996ab8cc51ab4e540b828ee`). |

## 2. Residual Dispositions & Verifiable Receipts

### 1. `J-CAL-01` — Predecessor-Bound Registered Installation Verification
- `SecurityCatalog::predecessorContract()` and `SecurityCatalog::verifyPredecessor(...)` derive the exact 68-migration canonical predecessor contract (`PREDECESSOR_EXACT_MATCH_MISMATCHES=0` across all 24 catalog sections vs `97b9bcdb`).
- `PersistentInstaller.php` restricts registered forward upgrades strictly to the single authorized additive migration (`2026_12_15_000001_create_calendar_authorities_table`) and runs `verifyPredecessor(...)` in BOTH `PersistentInstaller::install()` and `PersistentSecurity::preflight()` **before** any migration or `finalize.sql` mutation, while retaining exact postflight `SecurityCatalog::verify(...)`.
- Receipts on exact `d1c3f466`:
  - Hosted fresh + 54-migration upgrade (`548/548` PASS): [`installer/hosted-persistent-rehearsal.json`](installer/hosted-persistent-rehearsal.json)
  - Hosted independent security contract match (`matches: true`): [`installer/hosted-contract-comparison.json`](installer/hosted-contract-comparison.json)
  - Registered 68→69 forward upgrade + predecessor-drift refusal BEFORE mutation (`11/11` assertions TRUE): [`installer/registered-successor-upgrade-r3.json`](installer/registered-successor-upgrade-r3.json)
    - Proves injected pre-upgrade drift (`GRANT SELECT ON public.migrations TO kirion_g1b_app`, which `finalize.sql` would otherwise normalize) is **refused atomically before mutation**: `migrations = 68`, registry stays at `97b9bcdb`, `calendar_authorities` not created, drift not silently normalized.
    - Proves clean 68→69 forward upgrade preserves `installation_id`, user/event records (`revision = 1`), least-privilege `kirion_g1b_app` privileges (`t|t|f|f|t|f|f`), terminal revocation trigger, and idempotent R3 rerun.

### 2. `J-CAL-03` — Lifecycle Conflict Feedback & Recovery
- `Calendar/Index.tsx` and `CalendarEventDetails.tsx` now handle Inertia `errors.conflict` on `handleCancelEvent`, `handleArchiveEvent`, and `handleRestoreEvent`, surfacing `data-conflict-banner="true"` with `Reload Latest Event` / `Reload Latest` inside the Details dialog and at top-level for inline History/Archive list actions, synchronizing/clearing stale selections on reload.
- Focused Chromium screenshots on exact `d1c3f466` under `kirion_g1b_app` (`0` errors):
  - Details modal cancel conflict + `Reload Latest Event`: [`screenshots/calendar-r3-conflict-recovery.png`](screenshots/calendar-r3-conflict-recovery.png)
  - Inline History Archive conflict + `Reload Latest`: [`screenshots/calendar-r3-inline-archive-conflict.png`](screenshots/calendar-r3-inline-archive-conflict.png)

### 3. `J-CAL-R2-04` — Explicit Empty History/Archive Scope Selection & Navigation Persistence
- `CalendarController.php` distinguishes omitted `scopes` (defaults to all three) from explicit empty selection (`scopes=none` or `scopes=` → `[]`).
- `Calendar/Index.tsx` emits `scopes=none` when all three scopes are unchecked, syncs checkbox state with `recordFilters.scopes`, omits default `section=calendar` on ordinary Calendar navigation (preserving canonical `ux-refinement.test.mjs` URLs), and preserves active scope filters through section, pagination, and view/date navigation.
- Focused Chromium screenshot on exact `d1c3f466`:
  - History all-unchecked (`scopes=none` → `0` records, persisted into Archive tab): [`screenshots/calendar-r3-history-empty-scopes.png`](screenshots/calendar-r3-history-empty-scopes.png)

### 4. `NX-CAL-02/03` — Durable Terminal Revocation & Coherent Lifecycle Invalidation
- Added `calendar_authorities_revocation_attribution_chk` and `BEFORE UPDATE` PostgreSQL trigger `calendar_authorities_terminal_revocation_trigger` (`calendar_authorities_terminal_revocation_guard()`, `SQLSTATE 23514`, owned by `kirion_g1b_owner`, `REVOKE ALL FROM PUBLIC`) in `2026_12_15_000001_create_calendar_authorities_table.php` without expanding any runtime privileges. Once revoked, `kirion_g1b_app` cannot reactivate (`revoked_at = NULL`) or modify revocation attribution; active updates must set `revoked_at`.
- `CalendarAuthorityLifecycle.php` now revokes BOTH `department_manager` and `municipality_publisher` across department deactivation (`Department::updated`), employee unlinking (`Employee::updated` `user_id` change), employee deletion (`Employee::deleted`), transfer, separation, employment ineligibility, and account suspension/deactivation inside fail-closed `DB::transaction(...)` (nested savepoint when inside outer transition; only tolerates SQLSTATE `42P01`/`42S02`).
- `CalendarManualEventAccess.php` locks `User`, `Employee`, and `Department` (`lockForUpdate()`) during transactional create/mutate/grant/revoke operations.
- Qualified directly under `finalize.sql`-hardened `kirion_g1b_app` on isolated PG 16.15: `21/21` Calendar PHPUnit tests (`463` assertions) PASS + direct `psql` runtime-role terminal-revocation proof in `registered-successor-upgrade-r3.json`.

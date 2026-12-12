# ONE TALIBON — Consolidated Pilot Readiness Remediation Report (13 December 2026 PHT)

- **Mission:** `OT-PILOT-READINESS-REMEDIATION`
- **Directive:** [`Project-Intra-Smithy/engineering-hub#197#issuecomment-7655196951`](https://github.com/Project-Intra-Smithy/engineering-hub/issues/197#issuecomment-7655196951)
- **Paired START:** [`engineering-hub#197#issuecomment-7655240887`](https://github.com/Project-Intra-Smithy/engineering-hub/issues/197#issuecomment-7655240887) / evidence commit `ea39653c5c11d28165487eb44edf054427a10cbe`
- **Governance:** OperationForge `GLOBAL_SUPERVISED` (`L1_SUPERVISED`, `86238cd6eb86aafa9477535014fab3e46a5573c7`) + Ponytail full
- **Disposition:** **FULLY QUALIFIED ENGINEERING RELEASE CANDIDATE** — **Draft PR #89** passes **14/14 hosted GitHub Actions CI checks** (`Protected PG16` 12/12 + `TCDS Phase A` 2/2) and exact-SHA interactive desktop & mobile browser rehearsal (**NOT merged, NOT deployed to live VPS**). Human UAT acceptance remains **`0/21`** until real Talibon municipal users sign off.

---

## 1. Exact Release Candidate Identity & Lineage

| Field | Value |
|---|---|
| **Repository** | `Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026` |
| **Base (`origin/main`)** | `a142289ff6a2a7ce7ee773baefe1f1b955b96061` (verified live VPS runtime provenance) |
| **Candidate Branch** | `candidate/pilot-readiness-remediation` |
| **Candidate Commit SHA** | `8e4135961b1750154d784d90cae9b917f681f15a` |
| **Candidate Tree SHA** | `d2d29d32f6fd57be1a76a7345425ffafd1d3f089` |
| **Draft Pull Request** | https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/89 |
| **Preserved Frozen Provenance** | PR #88 (`fix/office-directory-enrollment-status` @ `6023364720a7c59e2c5a44ad1247e37c7b956780`) and PR #87 (`candidate/ot-planning-maps-experience-r1` @ `bb4d99fc9154c30f04c77b905a5a542acbfe41ea`) untouched |
| **Live VPS Status (`srv2146360`)** | **Untouched & Healthy** — `devtestportal-app-1` (`running healthy`, image `sha256:15b4edf592a47e861b58d165c6f0392aa6b5af8b9a03594afd2192662fc06f44`), `devtestportal-db-1` (`running healthy`), zero live edits/restarts/resets |

---

## 2. Consolidated Engineering Remediations (26 Bounded Files)

Zero database migrations, schema changes, `composer.json`/`package*.json` constraint changes, authentication/MFA weakens, workflow-state changes, RBAC/policy expansions, or custody invariant alterations were introduced.

1. **Office Directory Wording (reconciled from PR #88):**
   - `resources/js/pages/Departments/Index.tsx`, `tests/Frontend/office-directory-status.test.mjs`
   - Enrolled & routable offices (MPDO, ENG) now render **`Office enrolled and routable · Records access unavailable — authority pending`** instead of `office enrollment pending`. Unenrolled reference offices retain `office enrollment pending`. Zero unauthorized records links (`recordsHref` remains `null`).
2. **Planning Maps Experience (reconciled from PR #87 + rehearsal polish):**
   - `resources/js/pages/PlanningMaps/Index.tsx`, `resources/js/components/maps/{InteractiveReferenceMap,MapExplorerControls,MapGalleryCard,MapPlateDialog,MapStudioView}.tsx`, `tests/Frontend/m4-planning-suite-contract.test.mjs`
   - Interactive local OpenStreetMap (ODbL 1.0) Talibon explorer placed at top (`y = 506px`), 4 live OSM layer toggles, honest `Pending GIS` thematic overlay disclosure, real reference plate modal (Zoom/Night Mat/Paper Print/Print/Download) under CSP, zero fabricated SVG schematics, and removed raw markdown backticks from the spatial disclosure notice spotted during visual review.
3. **Performance, Polling Resilience & HTTP/3 Investigation:**
   - **Municipal seal (`public/brand/municipal.logo.png`):** Optimized from `2,719,362 B` (`2048×2048`) to `90,180 B` (`256×256` RGBA PNG, **96.68% reduction**, visually verified sharp with transparency preserved).
   - **Background polling coalescing (`resources/js/lib/backgroundSync.ts`, `resources/js/layouts/AppLayout.tsx`, `tests/Frontend/background-sync-coalescing.test.mjs`):** Added 45s per-user presence heartbeat cooldown + HTTP `429` `Retry-After` backoff and 8s notification feed fresh cache + in-flight deduplication + auth-expiry cache clear across Inertia page remounts. Server `throttle:12,1` preserved intact. Result in full multi-user rehearsal: **zero `429` errors**.
   - **Audit query optimization (`app/Http/Controllers/AuditController.php`):** Collapsed 4 separate 7-day `AuditLog` summary count queries into 1 single conditional SQL aggregate query (`CASE WHEN` + `COUNT(DISTINCT actor_user_id)`), reducing query count by 3 queries per `/audit` load (`TTFB ~684–912 ms` in local rehearsal).
   - **HTTP/3 empirical probe on live `https://devtestportal.talibonbohol.com` (read-only):** Tested normal Windows Chromium (no `--disable-quic`) across 3 cold contexts (`h2`, 0 stalls, `773–3892 ms`) and 5 sequential navigations (`nav 1: h2 1922 ms`, `nav 2–5: h3 248–664 ms`, 0 stalls). Prior 30s stall was caused by uncached 2.59 MB logo transfer. Reversible Caddyfile option (`servers { protocols h1 h2 }`) documented in Section 7 (`ENG-02`) without modifying live VPS.
4. **Compatible Defensive Content-Security-Policy (CSP):**
   - `app/Http/Middleware/SecurityHeaders.php`, `bootstrap/app.php`, `tests/Feature/SecurityHeadersCspTest.php`
   - Registered on `web` middleware; emits strict CSP using the exact dynamic SHA-256 hash of `resources/views/app.blade.php`'s appearance bootstrap script (`'sha256-BrpNc6t8AZL5ITCCOV0ztkOIxSzZLkbUxO1BA28Jok0='`), zero `'unsafe-inline'` or `'unsafe-eval'` in `script-src`, `object-src 'none'`, `frame-ancestors 'self'`, `frame-src 'self' blob:`, `img-src 'self' data: blob:`, plus `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, and `Referrer-Policy: strict-origin-when-cross-origin` without overwriting `DocumentController`'s stricter `no-referrer`. Result in full browser rehearsal: **zero CSP violations**.
5. **Genuine Overdue Verification & Configurable Idempotent Timed In-App Reminders:**
   - `config/workflow.php`, `app/Console/Commands/SendWorkRequestDueRemindersCommand.php`, `routes/console.php`, `tests/Feature/WorkRequestOverdueAndReminderTest.php`
   - Added `work-requests:send-due-reminders` scheduled hourly (`Asia/Manila`, `withoutOverlapping`), delivering idempotent in-app-only reminders (`due_soon` within configurable `due_soon_hours` once per due date; `overdue` once per Manila calendar day) scoped strictly to the currently assigned active user (falling back to the active/routable current office if the assigned employee is suspended/separated/ineligible, without ever notifying ineligible users or origin offices) via `PlatformNotificationService`, with zero external broadcast or invented escalation.
   - All unapproved municipal reminder policies remain env-configurable (`WORK_REQUEST_REMINDERS_ENABLED`, `WORK_REQUEST_REMINDERS_DUE_SOON_ENABLED`, `WORK_REQUEST_REMINDERS_OVERDUE_ENABLED`, `WORK_REQUEST_REMINDERS_DUE_SOON_HOURS`, `WORK_REQUEST_REMINDERS_UNASSIGNED_AUDIENCE` = `department_all` | `department_heads` | `none`).
   - Verified end-to-end with controlled `Carbon::setTestNow` clock progression across Dashboard KPIs, Escalations/Overdue queues, detail `dueState`, Overdue Report, CSV export, top-bar Bell popover, Dashboard right rail, reassignment (`action=assign`), office forwarding (`action=forward`), separated/ineligible assignee fallback, non-routable offices, all terminal states (`approved`, `disapproved`, `closed`), and policy configuration toggles (6 tests, 198 assertions).
6. **Authorized Minimal Security Dependency Refresh (`composer.lock` only, `composer.json` untouched):**
   - Updated only the 5 packages affected by Nov–Dec 2026 Packagist advisories plus 3 required transitive packages (0 removals): `guzzlehttp/guzzle` (`8.0.2 → 8.7.0`), `guzzlehttp/promises` (`3.0.1 → 3.2.0`), `guzzlehttp/psr7` (`3.0.0 → 3.6.1`), `laravel/framework` (`v13.44.1 → v13.46.0`), `laravel/pint` (`v1.30.5 → v1.32.3`), `league/commonmark` (`2.10.2 → 2.10.12`), `nesbot/carbon` (`3.13.2 → 3.15.2`), `symfony/polyfill-time` (`v1.42.0`).
   - Verified `composer validate --strict --no-check-publish`, `composer audit --locked` (0 advisories), `composer audit --locked --no-dev` (0 advisories), and 14/14 `scripts/ci/dependency-security-regressions.php` checks PASS.
7. **Usability & Browser Defects Found & Fixed During Rehearsal:**
   - `resources/js/components/dashboard/SystemOverview.tsx`: Replaced stale false text `"Account administration UI is not staged"` with a live `"Manage accounts & offices"` link to `/admin`.
   - `resources/js/pages/Dashboard.tsx`: Added permission-gated `"Audit & Security"` (`/audit`) header action for `sysadmin` (previously unreachable by any UI click) and `"Mayor's Office"` (`/mayor-office`) + `"Operational Reports"` (`/reports`) header actions for `executive_oversight`, while keeping server-authoritative `portalNavigation.ts` sidebar contract untouched.
   - `resources/js/pages/Admin/Index.tsx`: Fixed HTML5 `pattern` regex `[A-Za-z][A-Za-z0-9._\-]{2,63}` to eliminate Chromium `/v` Unicode Sets `SyntaxError` console error on `/admin`.
8. **Bounded Successor Lineage & Lockfile Verifier:**
   - `scripts/ci/verify-persistent-successor.py`: Anchored `MAIN_PR86 = 'a142289ff6a2a7ce7ee773baefe1f1b955b96061'`, added exact 26-file `PILOT_READINESS_PATHS` frozenset, mechanically verified `composer.json`/`package.json`/`package-lock.json` remain byte-identical to `BASE` and `composer.lock` changes only the exact 8 authorized security packages with 0 removals, and extended `--self-test` negative rejections.

---

## 3. Executed Checks, Hosted CI & Exact Evidence Crosswalk (`E0`–`E7`)

| Check | Level | Result | Exact Evidence / Notes |
|---|---|---|---|
| `python scripts/ci/verify-persistent-successor.py` & `--self-test` | `TESTED` | **PASS** | Bounded 26 paths, unchanged migrations/SQL/`composer.json`/`package*.json`, exact 8-package `composer.lock` delta, negative path rejection PASS |
| `composer validate --strict`, `composer audit --locked` (dev & `--no-dev`), `dependency-security-regressions.php` | `TESTED` | **PASS** | 0 security advisories; 14/14 dependency security regressions PASS |
| `php vendor/bin/pint --test` (all 8 changed/new PHP files, Pint v1.32.3) | `TESTED` | **PASS** | `{"tool":"pint","result":"passed"}` |
| `npm run types:check` & `npm run types:preview` | `TESTED` | **PASS** | 0 TypeScript errors |
| `npm run test:contracts` | `TESTED` | **PASS (134/134)** | Includes new `office-directory-status`, `background-sync-coalescing`, updated `m4-planning-suite-contract` |
| `npm run test:ux` (Chromium 320–1440px) | `TESTED` | **PASS (9/9)** | Zero layout/accessibility regressions |
| `npm run build` & `npm run build:preview` | `TESTED` | **PASS** | Clean production & preview Vite builds |
| Local Disposable PG16 Feature Tests (`SecurityHeadersCspTest`, `WorkRequestOverdueAndReminderTest`) | `TESTED` | **PASS (6/6, 198 assertions)** | Covers CSP, overdue consistency, eligibility, idempotency, reassignment, forwarding, separated/ineligible assignee fallback, non-routable office, all terminal states, and policy configurability |
| **Hosted CI — `TCDS Phase A presentation evidence` ([Run `49012776213`](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49012776213))** | `TESTED` | **PASS (2/2)** | `canonical-runtime` PASS (`3m24s`); `presentation` PASS (`6m25s`) on exact SHA `8e4135961b1750154d784d90cae9b917f681f15a` |
| **Hosted CI — `Functional completion - Protected PG16` ([Run `49012776194`](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49012776194))** | `TESTED` | **PASS (12/12)** | `aggregate gate`, `broker`, `browser`, `c01`, `c02`, `focused`, `full` (all 921 Feature tests), `g2a-roles`, `iam-cross-session`, `p0-cross-session`, `roles`, `task-cross-session` ALL GREEN on exact SHA `8e4135961b1750154d784d90cae9b917f681f15a` |
| **Exact-SHA Interactive Desktop & Mobile Browser Rehearsal (`8e413596` on `127.0.0.1:8011`)** | `RUNTIME_OBSERVED` | **PASS** | 21 viewports (`1440×900` & `390×844`): **0 CSP violations, 0 `429` errors, 0 JS page errors, 0 HTTP 500s, 0 horizontal overflow, 0 broken images**, `/audit` TTFB `649 ms`. Full end-to-end journeys verified via UI clicks & forms (see Section 4). |

---

## 4. Genuine Human-Style Browser Rehearsal Observations

Executed in Chromium against the exact compiled release candidate (`http://127.0.0.1:8011`) backed by disposable PostgreSQL 16 + isolated K3 custody broker outside `storage/`:

- **Public Homepage & Login (Desktop `1440×900` & Mobile `390×844`):** Crisp optimized seal, `Employee Login` click path to `/login`, CSP header emitted on every HTML document, zero overflow.
- **Sysadmin (`rc_sysadmin`):**
  - Fixed Office Directory visually verified: MPDO and Engineering clearly read **`Office enrolled and routable · Records access unavailable — authority pending`**; unenrolled offices (e.g., Treasurer) keep **`office enrollment pending`**; zero unauthorized records links.
  - Registered new employee (`Juan Dela Cruz`, ENG), issued one-time activation code, redeemed in clean context, enrolled TOTP MFA, observed one-time recovery codes (`Auth/MfaRecoveryCodes`), clicked `Continue to portal`, signed out; reloaded `/admin`, issued admin recovery code, redeemed + re-enrolled MFA cleanly.
  - Clicked new `Audit & Security` button on Dashboard -> `/audit` loaded cleanly with all 4 summary KPIs and recorded auth/activation events.
- **MPDO Head (`rc_mpdo_head`):**
  - `Ctrl+K` opened native `<dialog>` Command Palette cleanly; `Escape` dismissed.
  - Expanded `Development Planning` sidebar accordion -> `Available Planning Maps`: live Talibon OSM vector basemap rendered cleanly at top (`y = 506px`), 0 fake SVG schematics, live `Road Network (OSM)` toggle worked, `View Plate` modal rendered `Talibon 25-Barangay Political & Administrative Reference` with Zoom/Night Mat/Paper Print/Print/Download under strict CSP, `Register Map Plate` Map Studio opened cleanly, mobile `390×844` clean.
  - Created two real Work Requests (`TAL-2026-000179` For Information with manual PDF attachment `rehearsal-brief.pdf`; `TAL-2026-000180` For Approval), navigated `My Tasks`, `Search Portal`, `Document Center`, `Municipal Records`, `Official Memoranda`, `My Department`; confirmed `/messages` remains fail-closed `HTTP 403`.
- **ENG Head (`rc_eng_head`), ENG Staff (`rc_eng_staff`), & Synthetic Mayor Approver (`rc_mayor`):**
  - Genuine elapsed past-due item (`TAL-2026-000178`, due yesterday `23:59:59+08:00`) surfaced consistently across: ENG Dashboard `Office Overdue = 1` + red `Overdue` badge, top-bar Bell Popover (`OVERDUE WORK REQUEST REMINDER` `[Action]`), Dashboard right rail (`Official Memoranda & Updates`), `/transactions?view=escalations` (`Overdue · Dec 12, 2026`), Mayor's `/mayor-office` (`Municipal overdue = 1`), and Operational Reports `Overdue / Action Required` + CSV (`OVERDUE BY 1 hour`).
  - Full Work Request roundtrip (`TAL-2026-000179`): assigned to `Juan Dela Cruz` -> staff signed in, viewed assigned item, confirmed `Close Work Request` hidden -> ENG Head marked for review, returned to MPDO with `rehearsal-review.pdf` -> MPDO forwarded back -> ENG Head marked for review & executed `Close Work Request` -> closed with 7 immutable events, N03 custody receipt, and genuine `work-request-completion.pdf` (`960 B`), reflected immediately in `Completed Work` report CSV.
  - Authorized Mayor Approval (`TAL-2026-000180`): ENG Head marked for review & clicked `Send to Mayor's Office` -> Mayor clicked `Mayor's Office` header link on Dashboard -> reviewed `For Decision` queue -> clicked `Approve` -> rendered `Approved`.
  - All 6 Operational Reports selected via UI dropdown (`office-workload`, `transaction-aging`, `completed-work`, `overdue-action-required`, `correspondence-status`, `document-movement`) and all 6 CSV exports returned `HTTP 200`.
- **Non-blocking usability notes retained for future consideration (not blocking pilot):**
  - On `/admin`, after an employee activates in another session, the admin's already-open `/admin` page requires a manual reload to refresh the row button from `Reissue`/`Cancel` to `Recover` (standard MPA/Inertia behavior).
  - `/reports` is discoverable via `My Department -> Reports` (for Department Heads) and Dashboard KPI links / `Operational Reports` button (for Executive users), rather than a top-level sidebar entry (intentionally preserved per `CurrentPortalNavigationTest`).

---

## 5. 21-Item Phase 0 UAT Checklist Status (Engineering Evidence Only — Human Acceptance Remains `0/21`)

| # | Checklist Item | Engineering Status (Pre-Release RC) | Human Acceptance | Basis / Remaining Dependency |
|---|---|---|---|---|
| 1 | Employee login/logout | **PASS** | `0/21` Open | Password + TOTP MFA + UI Sign out verified across 5 roles on RC & live VPS |
| 2 | Role-based permissions | **PASS** | `0/21` Open | Admin, MPDO Head, ENG Head, ENG Staff, Mayor Approver boundaries + `/messages` 403 + guest PDF denial verified |
| 3 | Administrator account | **PASS** | `0/21` Open | Live `sysadmin` untouched; RC `/admin` + `/audit` + `SystemOverview` verified |
| 4 | Password reset/recovery | **PASS** | `0/21` Open | Admin-issued one-time recovery code -> `/activate-account` -> forced MFA re-enrollment verified in UI; MIS SOP in `MDR-07` |
| 5 | Create/submit request | **PASS** | `0/21` Open | Full UI form with combobox, priority, due date, and manual PDF upload verified |
| 6 | Receiving-office routing | **PASS** | `0/21` Open | MPDO -> ENG -> MPDO -> ENG -> Mayor routing persisted with immutable history |
| 7 | Personnel assignment | **PASS** | `0/21` Open | ENG Head assigned `Juan Dela Cruz`; staff queue visibility & non-close guard verified |
| 8 | Approval/return | **PASS** (RC technical) / **EXTERNAL_DECISION** (LGU scope) | `0/21` Open | Return + synthetic Mayor `Approve` verified on RC; real LGU Mayor enrollment & signatory policy require `MDR-02` |
| 9 | Status/progress | **PASS** | `0/21` Open | All live status badges, event timelines, and `/live` polling verified |
| 10 | Supporting uploads | **PASS** | `0/21` Open | Manual supporting PDF upload on creation, transition evidence PDF upload, and completion PDF verified |
| 11 | Completion/closure | **PASS** | `0/21` Open | Receiving-head N03 custody close + completion PDF verified on RC (external K3 broker) and live VPS |
| 12 | Office/employee dashboards | **PASS** | `0/21` Open | Sysadmin, MPDO Head, ENG Head, ENG Staff, and Mayor dashboards verified desktop & mobile |
| 13 | Pending/overdue | **PASS** | `0/21` Open | Genuine elapsed past-due request verified across Dashboard KPI, Escalations, Mayor workspace, Overdue Report & CSV |
| 14 | History/audit | **PASS** | `0/21` Open | Immutable routing events + `/audit` fast-load UI + direct Dashboard link verified |
| 15 | Notifications/reminders | **PASS** (in-app) / **EXTERNAL_DECISION** (cadence/channels) | `0/21` Open | Idempotent `work-requests:send-due-reminders` verified in Bell popover & right rail; LGU escalation/SMTP requires `MDR-04`, VPS cron requires `ENG-03` |
| 16 | Reports | **PASS** | `0/21` Open | All 6 reports + CSV exports (`HTTP 200`) verified including genuine overdue & completed work rows; LGU KPI policy in `MDR-08` |
| 17 | Mobile compatibility | **PASS** | `0/21` Open | Verified at `390×844` across Home, Planning Maps, ENG Dashboard, Office Directory, Reports (0 overflow) |
| 18 | Desktop compatibility | **PASS** | `0/21` Open | Verified at `1440×900` across all 5 role workspaces (0 overflow, 0 CSP/429/JS errors) |
| 19 | Loading/responsiveness | **PASS** (engineering) / **PARTIAL** (post-deploy WAN) | `0/21` Open | Logo cut 96.7% (`2.59 MB` -> `88.1 KB`), Audit SQL collapsed 4->1, 429s eliminated, HTTP/3 empirically probed; post-deploy WAN timing pending controlled deploy |
| 20 | Privacy/security | **PASS** | `0/21` Open | Strict dynamic-hash CSP (0 violations), 0 Composer audit advisories, 14/14 dependency security regressions, 12/12 Protected PG16 CI, MFA/RBAC/N03 preserved |
| 21 | User-friendly interface | **PARTIAL** (engineering fixes complete; human evaluation open) | `0/21` Open | Office Directory label, `SystemOverview` stale label, `/audit` & Mayor links, `/admin` regex, and Planning Maps backticks fixed; human LGU evaluation required |

---

## 6. Talibon Municipal Decision Register

Published as a standalone non-technical register:
- Local operator path: `C:/dev/TAL/artifacts/OT-VPS-ARCHITECTURE-R1/pilot-readiness-rc-20261213/TALIBON-MUNICIPAL-DECISION-REGISTER-20261213.md`
- Evidence checkout path: `.forge/evidence/ot-vps-operational-qa-r1/pilot-readiness-rc-20261213/TALIBON-MUNICIPAL-DECISION-REGISTER-20261213.md`
- Contains `MDR-01`–`MDR-08` strictly for Talibon LGU (`MDR-01` & `MDR-08` `BLOCKS_PILOT`; `MDR-02` conditional; `MDR-03`–`MDR-07` `DEFERRABLE` for bounded pilot) and separates `ENG-01`–`ENG-05` strictly for Engineer Kirch.

---

## 7. Controlled Deployment & Rollback Plan (Ready When Engineer Authorizes)

**Do not execute until Engineer Kirch approves/merges PR #89 and explicitly authorizes VPS deployment:**

1. **Merge & provenance:** Review and merge Draft PR #89 (`candidate/pilot-readiness-remediation` @ `8e4135961b1750154d784d90cae9b917f681f15a`, **14/14 hosted CI PASS**) through normal protected merge to `main`.
2. **Pre-deploy live snapshot (read-only/reversible):** Record current running image ID (`sha256:15b4edf592a47e861b58d165c6f0392aa6b5af8b9a03594afd2192662fc06f44`) and keep `/opt/devtestportal/infra/private/app.env`, `APP_KEY`, DB volume `devtestportal_db_data`, custody bind mount `/var/lib/one-talibon/custody`, and `sysadmin` / pilot accounts completely untouched. Zero migrations required.
3. **Build & deploy:** Build new immutable runtime image from merged `main` commit (`one-talibon-runtime:<short_sha>`), update image tag in `/opt/devtestportal/infra/compose.yaml`, run `docker compose up -d app`, verify container health (`33:33`, read-only rootfs, TLS verify-full/SCRAM).
4. **Optional reversible Caddyfile option (`ENG-02`):** Keep HTTP/3 enabled (verified 0 stalls once 2.59 MB logo is replaced), OR add global `servers { protocols h1 h2 }` to `/opt/devtestportal/infra/Caddyfile` and reload Caddy if lower uniform WAN TTFB is preferred.
5. **Optional reminder scheduler (`ENG-03`):** Add non-root host cron invoking `docker exec -u 33:33 devtestportal-app-1 php artisan schedule:run >> /var/log/one-talibon-scheduler.log 2>&1` every minute (runs `work-requests:send-due-reminders` hourly in `Asia/Manila`).
6. **Post-deploy live verification:** Confirm `https://devtestportal.talibonbohol.com` serves new 90 KB logo, CSP header, fixed Office Directory label, PR #87 Planning Maps, and zero 429/CSP errors using existing `sysadmin` / pilot accounts.
7. **Instant rollback:** Restore prior image tag (`sha256:15b4edf592a47e861b58d165c6f0392aa6b5af8b9a03594afd2192662fc06f44`) in `compose.yaml` and run `docker compose up -d app` (zero schema rollback needed).

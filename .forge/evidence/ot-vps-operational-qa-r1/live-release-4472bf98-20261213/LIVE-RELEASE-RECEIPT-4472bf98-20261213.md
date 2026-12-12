# ONE TALIBON — Consolidated Live Pilot Release Receipt (`4472bf98`, 13 December 2026 PHT)

- **Mission:** `OT-PILOT-READINESS-REMEDIATION` (continuing from `#7657956455`, handoff `#7658099970`, non-author acceptance `#7658188305`, and Engineer merge `#7658310972`)
- **Technical Authority:** Engineer Kirch Ivan Balite
- **Executor:** Antigravity (`GLOBAL_SUPERVISED` / `L1_SUPERVISED`, OperationForge `86238cd6eb86aafa9477535014fab3e46a5573c7`, Ponytail full)
- **Live Target:** https://devtestportal.talibonbohol.com (`srv2146360`)
- **Disposition:** **LIVE PILOT RELEASE DEPLOYED & VERIFIED** — operational system ready for actual municipal evaluation. Human UAT acceptance remains **`0/21`** (`NOT_RUN` by real municipal users); no evaluation `START`/`PASS` or Siris activation asserted.

---

## 1. Exact Merge, Build, Package & Container Identity

| Artifact | Verified Exact Value |
|---|---|
| **Repository** | `Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026` |
| **Merged PR** | [PR #89](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/89) (`MERGED` by `Kirch-Nairu` at `2026-12-12T19:26:27Z`; `Kirion-Jane` formal `APPROVED` review `6314867811`) |
| **Canonical `origin/main` SHA** | `4472bf980bac4504f7da1deabbca6086bf707ac0` (parents `a142289ff6a2a7ce7ee773baefe1f1b955b96061` + `8e4135961b1750154d784d90cae9b917f681f15a`) |
| **Exact Tree SHA Parity** | `d2d29d32f6fd57be1a76a7345425ffafd1d3f089` == qualified PR #89 tree SHA (**EXACT MATCH**) |
| **Hosted CI on Exact Qualified Head** | `Protected PG16` [Run `49012776194`](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49012776194) **12/12 PASS** (921 tests, 13,054 assertions, 0 Composer advisories) + `TCDS Phase A` [Run `49012776213`](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/actions/runs/49012776213) **2/2 PASS** |
| **Linux Package Manifest SHA-256** | `105604225157aa2f3e1ae1267e22102193981cd74bc06c22ce91cf3403c88f4e` (`8,020` files) |
| **Verified Installer Launcher SHA-256** | `800849047fe4ea4cd5cf26f1308fe7aa42046642dba1ad82d6b081a724e1bef1` |
| **Deployed Immutable Image** | `one-talibon-runtime:4472bf980bac` · `sha256:e6d5b4b15b081a228603214dbdf571fe46b06402fe0bbd33b9d2c867c4b2bdc8` |
| **Retained Rollback Image & Backups** | `one-talibon-runtime:a142289ff6a2` · `sha256:15b4edf592a47e861b58d165c6f0392aa6b5af8b9a03594afd2192662fc06f44`; `/opt/devtestportal/infra/compose.yaml.pre-4472bf98` (`0600`); `/opt/devtestportal/infra/private/app.env.pre-4472bf98` (`0600`) |

---

## 2. Live Runtime Posture, HTTP/3, Scheduler & Continuity Verification (`RUNTIME_OBSERVED`)

- **Container Runtime:** `devtestportal-app-1` (`healthy`, `33:33`, `rootfs_read_only: true`, `restarts: 0`), `devtestportal-db-1` (`healthy`, untouched), `devtestportal-caddy-1` (`running`, untouched). `health.py`: `issues: []`, `tls_login_http: 200`, `184.7 GB` disk free, `15.2 GB` RAM available.
- **HTTP/3 Retained:** `/opt/devtestportal/infra/Caddyfile` untouched; live HTTPS emits `alt-svc: h3=":443"; ma=2592000`; live Chromium browser walkthrough verified both **`h2`** and **`h3`** upgrades with **0 stalls**.
- **Scheduled Reminders Explicitly Disabled:**
  - Set `WORK_REQUEST_REMINDERS_ENABLED=false` in `/opt/devtestportal/infra/private/app.env` (`0600`, all existing keys/`APP_KEY`/DB credentials untouched).
  - Verified inside non-root container: `docker exec -u 33:33 devtestportal-app-1 php artisan work-requests:send-due-reminders` → **`Work request reminders are disabled.`**
  - Host timers verified: only `one-talibon-health.timer` active; **zero** reminder scheduler timers or cron jobs installed.
- **Live Security Headers & Asset Optimization Verified:**
  - `Content-Security-Policy`: `default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'; object-src 'none'; script-src 'self' 'sha256-BrpNc6t8AZL5ITCCOV0ztkOIxSzZLkbUxO1BA28Jok0='; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-src 'self' blob:; worker-src 'self' blob:`
  - `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`
  - `/brand/municipal.logo.png`: `content-length: 90180` (down from `2,719,362` bytes — 96.68% reduction).
- **Database, Account, Custody & Security Continuity (Pre-Deploy → Post-Walkthrough):**
  - Migrations: `68` (unchanged); Installer registry rows: `1` (unchanged); Elevated managed DB roles: `0` (unchanged).
  - Active MFA-enrolled accounts: exact `4` (`sysadmin`, `uat_planning_head`, `uat_engineering_head`, `uat_eng_staff`, zero credential/MFA changes); Offices: exact `3` (`ADMIN`, `MPDO`, `ENG`).
  - Transactions: `2 → 3` (all closed: `TAL-2026-000001`, `TAL-2026-000002`, and new live verification request `TAL-2026-000003`); Terminal custody receipts: `2 → 3`; Documents: `4 → 7`.

---

## 3. Live User-Style Browser Walkthrough Results (`https://devtestportal.talibonbohol.com`)

Executed in normal Chromium (no `--disable-quic`) across Desktop (`1440×900`) and Mobile (`390×844`) viewports using real UI clicks, forms, and TOTP MFA logins:

- **Zero Runtime Errors:** `consoleErrors: 0`, `pageErrors: 0`, `cspViolations: 0`, `rateLimit429s: 0`, `http5xx: 0`, `overflowViolations: 0`, `brokenImgViolations: 0`.
- **Live WAN Responsiveness:** Cold Public Home TTFB **`97 ms`** / Load **`856 ms`** (`logoTransferBytes: 90,480 B`); Sysadmin `/audit` TTFB **`89 ms`** / Load **`681 ms`**; presence heartbeats coalesced to `14` total POSTs across 4 roles and 20+ page transitions; protocols observed: **`h2`, `h3`**.
- **Read-Only Live Journeys Verified:**
  - Public Home → visible `Employee Login` → `/login` (Desktop & Mobile); guest `/dashboard` denied (`302 → /login`).
  - `sysadmin` (strictly read-only): Dashboard shows **`Audit & Security`** button and **`Manage accounts & offices`** link (stale `"Account administration UI is not staged"` text absent); Fixed Office Directory confirms MPDO & ENG display **`Office enrolled and routable · Records access unavailable — authority pending`**, Treasurer retains `office enrollment pending`, `0` unauthorized records links; `/admin` displays all 4 active MFA accounts with `0` console regex errors; `/audit` loads in `89 ms` TTFB.
  - `uat_planning_head`: `Ctrl+K` native Command Palette opens/dismisses; **Planning Maps PR #87** renders live local Talibon OpenStreetMap explorer at top (`y = 506px`), `0` fake SVGs, `0` raw disclosure backticks, live `Road Network (OSM)` toggle, **`View Plate`** modal (`Talibon 25-Barangay` reference plate) opens cleanly under live CSP, `Register Map Plate` studio opens/dismisses, Mobile `390×844` clean; navigated `My Tasks`, `Search Portal`, `Document Center`, `Municipal Records`, `Official Memoranda`, `My Department`, `Calendar`; `/messages` confirmed fail-closed `403`.
  - `uat_eng_staff`: Verified assigned request in personal queue, downloaded supporting PDF (`HTTP 200`, valid `%PDF-`), confirmed `Close Work Request` hidden for `department_staff`, checked Mobile `390×844` dashboard, UI Sign out.
  - `uat_engineering_head`: Opened top-bar **Notifications Bell Popover** (arrival notice for `TAL-2026-000003` displayed); opened `My Department → Reports`, exercised all 6 Operational Reports + CSV exports (`6/6 HTTP 200`, `completed-work` includes `TAL-2026-000003`); verified Mobile `390×844` Dashboard, Fixed Office Directory, and Reports; UI Sign out.
- **Authorized Synthetic Live Mutation Executed (Exactly One Request):**
  - Created `TAL-2026-000003` (`[Live Pilot Release Verification] Drainage Culvert Assessment`, MPDO → ENG `For Information`) with manual supporting PDF `live-pilot-brief.pdf` (`641 B`) → Assigned to `uat_eng_staff` → `Mark for Review` → `Return to Origin` with `live-pilot-review.pdf` (`638 B`) → MPDO `Forward` to Engineering → Re-assigned → `Mark for Review` → **`Close Work Request`** under N03 custody → `8` immutable routing events, `1` new terminal receipt (`total: 3`), valid `work-request-completion.pdf` (`955 B` stored / downloaded `HTTP 200` valid `%PDF-`), guest download denied (`302 → /login`).

---

## 4. Known Remaining Limitations & Boundaries (Honest Separation of Live vs Disposable Evidence)

1. **Scheduled reminders disabled on live (`WORK_REQUEST_REMINDERS_ENABLED=false`, zero active timer):** Per Engineer directive and Jane's non-author review, live scheduled reminders remain disabled until Talibon approves `MDR-04` and concurrent current-holder/terminal revalidation at delivery is qualified. Candidate sequential eligibility, idempotency, reassignment, forwarding, ineligible-assignee fallback, closure, and configurability were verified in disposable PG16 (`6/6` tests, 198 assertions) and exact-SHA rehearsal (`8e413596`).
2. **Mayor's Office live approval not exercised on live VPS:** No live `MAYOR` office or `mayor_approver` account was invented (pending `MDR-02`). Authorized synthetic Mayor `Approve` was verified in disposable PG16 browser rehearsal (`8e413596`).
3. **Past-due overdue clock not tampered on live VPS:** Live database rows and system clock were kept untouched. Genuine elapsed past-due consistency across Dashboard KPIs, Escalations queue, Mayor workspace, Overdue Report, and CSV was verified in disposable PG16 (`8e413596` + `WorkRequestOverdueAndReminderTest`).
4. **Original external TOR PDF unavailable in repository:** No contractual TOR compliance is claimed (`TOR clause unavailable in repository`).
5. **Human UAT acceptance remains `0/21`:** Technical engineering and live browser verification are complete; formal Phase 0 evaluation `START` and `PASS` require named Talibon LGU evaluators (`MDR-01`, `MDR-08`).

---

## 5. Standalone Talibon Municipal Decision Register (`MDR-01`–`MDR-08`)

Preserved separately as an LGU-facing deliverable:
- Local operator path: `C:/dev/TAL/artifacts/OT-VPS-ARCHITECTURE-R1/pilot-readiness-rc-20261213/TALIBON-MUNICIPAL-DECISION-REGISTER-20261213.md`
- Evidence checkout path: `.forge/evidence/ot-vps-operational-qa-r1/pilot-readiness-rc-20261213/TALIBON-MUNICIPAL-DECISION-REGISTER-20261213.md`
- **Mandatory pilot prerequisites (`BLOCKS_PILOT`):** `MDR-01` (verified pilot office roster, employee directory & designated office heads), `MDR-08` (named human UAT evaluators & Phase 0 acceptance criteria), and `MDR-02` (conditional — blocks pilot only if Mayor's Office approval is in Phase 0 scope).
- **Deferrable for bounded MPDO ↔ ENG pilot (`DEFERRABLE`):** `MDR-03` (origin-office completion notice fallback designees), `MDR-04` (reminder cadence, escalation & external channels), `MDR-05` (cross-office records authority & retention), `MDR-06` (official municipal planning plates & GIS overlays), `MDR-07` (official office email registry & offboarding SLA; blocks full production rollout).

---

## 6. Instant Rollback Procedure (Verified Retained on `srv2146360`)

```bash
cp -p /opt/devtestportal/infra/compose.yaml.pre-4472bf98 /opt/devtestportal/infra/compose.yaml
cp -p /opt/devtestportal/infra/private/app.env.pre-4472bf98 /opt/devtestportal/infra/private/app.env
docker compose -f /opt/devtestportal/infra/compose.yaml up -d --no-deps app
python3 /root/one-talibon-operations-r1/health.py
```
(Zero schema rollback required; rollback image `sha256:15b4edf592a47e861b58d165c6f0392aa6b5af8b9a03594afd2192662fc06f44` remains resident on host.)

# Talibon Municipal Decision Register — ONE TALIBON Pilot Readiness (13 December 2026 PHT)

**Purpose:** Isolate every unresolved question that requires factual input, policy confirmation, or administrative authorization from the Municipality of Talibon (LGU). Engineering-owned technical defects (Office Directory copy, logo payload size, CSP headers, polling coalescing, Audit query speed, Planning Maps UX, overdue consistency, and idempotent in-app reminders) are resolved separately in the engineering release candidate and are **not** delegated to Talibon here.

**Source & TOR provenance disclosure:**
- The original external Terms of Reference (TOR) PDF/document is **not committed inside this repository**; therefore, exact TOR section/clause numbers cannot be verified from Git and are marked `TOR clause unavailable in repository` rather than asserted.
- Repository governing authority cited below: `.forge/AUTHORITY.md`, `.forge/NEST.md` (line 165), `.forge/contracts/COMMON_CORE_ACCELERATED_DELIVERY_LGU_DECISIONS.md` (`LGU-01`–`LGU-13`), `.forge/memory/WORKFLOW-DISCOVERY-AUTHORITY-TRACK.md`, and `.forge/memory/WORK-PACKAGE-REGISTER.md`.
- No official employee names, office heads, signatories, statutory SLAs, or certified municipal maps have been invented.

---

## Part 1 — Genuine Talibon LGU Municipal Inputs & Decisions

### MDR-01 — Official Pilot Office Roster, Employee Directory & Designated Office Heads
- **Plain-language question:** Which specific municipal offices and named active employees should participate in the live Talibon pilot, and who is the officially designated Department Head and authorized staff for each participating office?
- **Why needed:** The portal enforces strict server-side identity, employment, and office-membership boundaries. Currently only `System Administration (ADMIN)`, `Municipal Planning and Development Office (MPDO)`, and `Municipal Engineering Office (ENG)` are enrolled with synthetic test accounts (`uat_planning_head`, `uat_engineering_head`, `uat_eng_staff`).
- **Actual current default / behavior:** Only 3 offices enrolled (`ADMIN`, `MPDO`, `ENG`); 37 other reference directory offices show `"office enrollment pending"`; no real municipal employee roster is loaded.
- **Proposed option(s):**
  - *Option A (Recommended for bounded pilot):* Provide the verified list of MPDO and Engineering personnel (full name, employee number, position title, employment type, official contact email if any, and portal role: `department_head`, `department_staff`, or `employee`).
  - *Option B (Expanded pilot):* Provide the same verified roster for additional participating offices (e.g., Office of the Mayor, HRMO, Budget, Accounting, Treasury, Sangguniang Bayan).
- **Who at LGU can answer:** Municipal Human Resource Management Office (HRMO) + Municipal Administrator / Pilot Sponsor + participating Department Heads.
- **Impact if unanswered:** Real Talibon personnel cannot be onboarded with verified identities; UAT remains limited to synthetic engineering accounts.
- **Pilot gating:** **`BLOCKS_PILOT`** (cannot begin real-user LGU pilot without verified pilot personnel).
- **Authority basis:** `.forge/AUTHORITY.md`; `.forge/NEST.md:165`; `TOR clause unavailable in repository`.

### MDR-02 — Work Request Routing, Approval Authority & Mayor's Office Applicability
- **Plain-language question:** Which categories of inter-office Work Requests require routing to the Office of the Mayor for formal `Approve` / `Disapprove` decision, which may be closed directly by the receiving Department Head, and who is legally authorized to act as `mayor_approver` (or designated alternate)?
- **Why needed:** The application supports both receiving-office Department Head closure (e.g. `"For Information"`) and `Send to Mayor's Office` -> `Approve` / `Disapprove` (`mayor_approver` role), but engineering cannot invent municipal signatory or approval thresholds.
- **Actual current default / behavior:** Receiving-office `department_head` can close `"For Information"` requests; `Send to Mayor's Office` / `Approve` / `Disapprove` requires an enrolled `MAYOR` office and `mayor_approver` account (neither is enrolled on live staging). `system_admin` is strictly prohibited from exercising Mayor or office workflow authority.
- **Proposed option(s):**
  - *Option A (Pilot MPDO ↔ ENG only):* Confirm that Phase 0 pilot exercises inter-office MPDO ↔ ENG routing, assignment, return, and receiving-head closure only, deferring Mayor's Office approval routing to the next phase.
  - *Option B (Include Mayor's Office in pilot):* Enroll the Office of the Mayor, designate the authorized `mayor_approver` (and any `mayor_staff`), and specify which request types/actions require executive approval vs department-head closure.
- **Who at LGU can answer:** Office of the Municipal Mayor + Municipal Administrator + participating Department Heads.
- **Impact if unanswered:** Mayor approval/disapproval cannot be evaluated with authoritative rules during pilot (Item 8 of the 21-item checklist stays partial on approval).
- **Pilot gating:** **`DEFERRABLE`** if pilot scope is explicitly limited to MPDO ↔ ENG operational routing; **`BLOCKS_PILOT`** if Mayor's Office approval is required for Phase 0 acceptance.
- **Authority basis:** `.forge/contracts/COMMON_CORE_ACCELERATED_DELIVERY_LGU_DECISIONS.md` (`LGU-04`, `LGU-08`); `.forge/memory/WORK-PACKAGE-REGISTER.md` (line 1121); `TOR clause unavailable in repository`.

### MDR-03 — Origin-Office Completion Notice Designees (Delivery-Gap Exception Policy)
- **Plain-language question:** When a Work Request is closed by a receiving office and the original initiating employee is unavailable, separated, or transferred, who inside the origin office is officially designated to receive completion notices and resolve delivery-gap exceptions?
- **Why needed:** Under the verified N03 custody contract, closing a request only notifies the eligible original requester and explicitly designated responsible origin-office personnel — never arbitrary same-office staff. If no eligible recipient exists, an append-only delivery-gap exception is raised.
- **Actual current default / behavior:** Only eligible initiating requester (`created_by_user_id`) and verified designated personnel are notified; otherwise an `ops009_origin_delivery_exceptions` record is opened for department-head follow-up (`Origin notice exceptions` queue).
- **Proposed option(s):**
  - *Option A (Recommended):* Confirm that each office's designated Department Head (or named Records Officer) is the fallback designee for origin-office completion notices and exception resolution.
  - *Option B:* Designate specific per-office Records Liaison staff per office.
- **Who at LGU can answer:** Municipal Administrator + HRMO + Records Unit / Department Heads.
- **Impact if unanswered:** Delivery exceptions remain technically safe (no silent drop, no unauthorized leak), but LGU staff will not have an approved operational SOP for resolving them.
- **Pilot gating:** **`DEFERRABLE`** (safe fail-closed technical behavior already active; SOP needed before full municipal rollout).
- **Authority basis:** `.forge/memory/WORK-PACKAGE-REGISTER.md` (line 1121); `routes/web.php:201-205`; `TOR clause unavailable in repository`.

### MDR-04 — Timed Reminder Cadence, Escalation Rules & External Notification Channels
- **Plain-language question:** What exact reminder schedule (e.g., 24h before due, daily when overdue), escalation ladder (e.g., notify Department Head or Municipal Administrator after X days overdue), and delivery channels (in-app only vs official email/SMS) does Talibon authorize?
- **Why needed:** Engineering implemented safe, idempotent, in-app-only reminders (`work-requests:send-due-reminders` hourly in `Asia/Manila`, 24h due-soon + daily overdue to the current assigned employee or accountable office only) without inventing escalation or external broadcasts.
- **Actual current default / behavior:** In-app notifications only (`MAIL_MAILER=log`, zero external email/SMS), 24-hour due-soon reminder once per due date, daily overdue reminder once per Manila calendar day, scoped strictly to the current assigned holder (or current accountable office if unassigned), zero cross-office or executive escalation. Default priority SLAs in `config/workflow.php`: Normal = 5 days, High = 3 days, Urgent = 1 day (engineering defaults, not validated LGU SLAs).
- **Proposed option(s):**
  - *Option A (Recommended for pilot):* Accept the conservative in-app-only 24h due-soon / daily overdue reminder cadence for Phase 0 pilot, with no external email/SMS or automatic escalation.
  - *Option B:* Provide written LGU SLA durations per request type, escalation thresholds (who gets notified and after how many business days), and authorize official municipal SMTP/email credentials if email reminders are required.
- **Who at LGU can answer:** Municipal Administrator + Department Heads + MIS/IT Officer (for official SMTP/email if requested).
- **Impact if unanswered:** In-app due-soon and overdue reminders still function safely without spam or data leakage, but formal SLA compliance and executive escalation remain unconfigured.
- **Pilot gating:** **`DEFERRABLE`** (in-app reminders work safely for pilot; LGU SLA/escalation policy needed before production enforcement).
- **Authority basis:** `.forge/contracts/COMMON_CORE_ACCELERATED_DELIVERY_LGU_DECISIONS.md` (`LGU-08`, `LGU-10`); `.forge/NEST.md:165`; `TOR clause unavailable in repository`.

### MDR-05 — Records-Access Authority, Retention, Classification & Office Directory Records Links
- **Plain-language question:** Which roles and offices are officially authorized to browse or export the Municipal Records Register (`/records`) and Document Center across offices, and what document classification, retention, and legal-hold rules apply?
- **Why needed:** In the Office Directory (`/departments?view=directory`), every office card intentionally withholds a direct `"Open authorized office records"` link (`recordsHref: null`) so directory browsing never expands records authority.
- **Actual current default / behavior:** Directory shows `"Office enrolled and routable · Records access unavailable — authority pending"` for enrolled offices (in the consolidated RC) and `"office enrollment pending"` for unenrolled offices. Records and Document Center restrict access strictly to documents whose linked parents the actor is authorized to view; no auto-publication or auto-deletion exists.
- **Proposed option(s):**
  - *Option A (Recommended for pilot):* Keep per-office/per-transaction strict visibility (no cross-office records browsing from the directory) during Phase 0 pilot.
  - *Option B:* Issue a written Records Access & Retention Policy defining which office roles (e.g., Municipal Records Officer, Mayor, Administrator) may view cross-office registers and under what classification levels (`internal`, `confidential`, `restricted`).
- **Who at LGU can answer:** Municipal Records Office / Municipal Secretary + Data Privacy Officer (RA 10173 compliance) + Municipal Administrator.
- **Impact if unanswered:** Enrolled offices safely retain transaction-scoped document access, while cross-office records directory links remain intentionally disabled.
- **Pilot gating:** **`DEFERRABLE`** (pilot offices can upload, view, and download all evidence on their own routed requests today).
- **Authority basis:** `.forge/contracts/COMMON_CORE_ACCELERATED_DELIVERY_LGU_DECISIONS.md` (`LGU-06`, `LGU-09`); `app/Services/OfficeDirectoryCatalog.php`; `TOR clause unavailable in repository`.

### MDR-06 — Official Municipal Planning Plates, CLUP, Zoning & DRRM/Hazard GIS Data
- **Plain-language question:** Can MPDO / MDRRMO supply official municipal cartographic plates (PDF/high-resolution images) and/or certified GIS layers (CLUP, Zoning, Flood/Landslide Hazard, Road/Infrastructure overlays) for Planning Maps?
- **Why needed:** The portal ships with open-licensed OpenStreetMap Talibon vector layers (roads, waterways, coastline/barangays, labels) and lawful CC BY-SA 4.0 reference plates, and deliberately refuses to fabricate official CLUP/Zoning/Hazard overlays.
- **Actual current default / behavior:** Interactive Talibon OSM basemap with 4 live vector layer toggles + 5 public reference plates; official thematic overlays are explicitly labeled `Pending GIS`; MPDO staff can upload real PDF/image cartographic plates per Planning Map record via protected Supporting Documents.
- **Proposed option(s):**
  - *Option A (Recommended for pilot):* Proceed with pilot using the live OSM basemap + MPDO uploading 1–3 real official municipal PDF/image map plates through the portal's protected attachment workflow.
  - *Option B:* Supply certified municipal GeoJSON/Shapefile layers (CLUP, Zoning, Hazard) with written provenance and release approval for a future GIS integration milestone.
- **Who at LGU can answer:** Municipal Planning and Development Coordinator (MPDC) + Municipal Disaster Risk Reduction and Management Officer (MDRRMO) + Municipal Assessor.
- **Impact if unanswered:** Planning Maps remains usable with OSM basemap and manual plate uploads, but official CLUP/Hazard map overlays remain marked `Pending GIS`.
- **Pilot gating:** **`DEFERRABLE`** (does not block Phase 0 workflow/pilot UAT).
- **Authority basis:** `docs/planning/TALIBON-BASEMAP-PROVENANCE.md`; `.forge/memory/OT-PLANNING-MAPS-FIX-R1.md`; `TOR clause unavailable in repository`.

### MDR-07 — Official Municipal Domain Email Identity, Account Recovery & Offboarding SLA
- **Plain-language question:** Does Talibon have official office/employee email addresses (`@talibonbohol.com` or equivalent), and what is the approved administrative procedure/SLA for issuing one-time account activation/recovery codes and revoking access upon employee separation or transfer?
- **Why needed:** The portal uses administrator-issued one-time activation/recovery codes (`Accounts & Access`), mandatory TOTP MFA for privileged roles, and immediate session revocation on suspension.
- **Actual current default / behavior:** `Office digital identity` shows `"Awaiting official office email registry"`; activation/recovery codes are shown once to `system_admin` for private out-of-band handoff; privileged roles require TOTP MFA with zero exemptions (`LGU-13`); separated/suspended employees lose access immediately (`LGU-01`, `LGU-07`).
- **Proposed option(s):**
  - *Option A (Recommended for pilot):* Use in-person/private MIS administrator handoff of one-time activation/recovery codes during pilot, keeping MFA mandatory for all privileged roles.
  - *Option B:* Provide the official office email registry and written MIS account-lifecycle SOP (onboarding verification, recovery identity check, offboarding revocation window).
- **Who at LGU can answer:** Municipal MIS / IT Administrator + HRMO + Data Privacy Officer.
- **Impact if unanswered:** Accounts can still be provisioned and recovered safely by MIS via one-time codes, but official office emails and formal HR-to-MIS offboarding SLAs remain undocumented.
- **Pilot gating:** **`DEFERRABLE`** for bounded pilot (with Option A MIS private handoff); **`BLOCKS_PRODUCTION`** before municipality-wide rollout.
- **Authority basis:** `.forge/contracts/COMMON_CORE_ACCELERATED_DELIVERY_LGU_DECISIONS.md` (`LGU-01`, `LGU-07`, `LGU-13`); `TOR clause unavailable in repository`.

### MDR-08 — Designated Human UAT Evaluators, Official KPIs & Phase 0 Acceptance Sign-Off Criteria
- **Plain-language question:** Who are the named Talibon LGU evaluators authorized to execute and sign off on the 21-item Phase 0 UAT checklist, what pass criteria constitute pilot acceptance (and formal evaluation `START` / `PASS`), and are any specific municipal KPI definitions required in Reports?
- **Why needed:** Engineering browser rehearsals verify technical readiness only (`0/21` human accepted); municipal acceptance and production Day 1 require real LGU evaluators.
- **Actual current default / behavior:** Human acceptance checklist is `0/21`; Operational Reports display factual operational counts (`office-workload`, `transaction-aging`, `completed-work`, `overdue-action-required`, `correspondence-status`, `document-movement`) without claiming official LGU KPI formulas (`LGU-12`).
- **Proposed option(s):**
  - *Option A (Recommended):* Name 2–4 LGU pilot evaluators (e.g., MPDO head/staff, Engineering head/staff, MIS/Admin representative) and confirm the 21-item checklist as the Phase 0 UAT sign-off instrument.
  - *Option B:* Add any required LGU-specific acceptance scenarios or KPI definitions in writing prior to evaluation `START`.
- **Who at LGU can answer:** Municipal Pilot Sponsor / Municipal Administrator + MPDO & Engineering Heads.
- **Impact if unanswered:** Pilot UAT cannot legally transition from engineering readiness (`0/21`) to formal human UAT `START` and `PASS`.
- **Pilot gating:** **`BLOCKS_PILOT`** (required to start and conclude human UAT acceptance).
- **Authority basis:** `.forge/AUTHORITY.md`; `.forge/contracts/COMMON_CORE_ACCELERATED_DELIVERY_LGU_DECISIONS.md` (`LGU-12`); `TOR clause unavailable in repository`.

---

## Part 2 — Engineer Kirch Product & Release Decisions (Separate from Talibon LGU)

These decisions belong strictly to **Technical Authority (Engineer Kirch Ivan Balite)**, not Talibon municipal personnel:

| ID | Engineering / Release Decision | Current State & Recommendation |
|---|---|---|
| `ENG-01` | **Release candidate merge & controlled VPS deployment** | Review consolidated Draft PR #89 (`candidate/pilot-readiness-remediation` @ `8e4135961b1750154d784d90cae9b917f681f15a`, tree `d2d29d32f6fd57be1a76a7345425ffafd1d3f089`) with **14/14 hosted CI PASS** (`Protected PG16` 12/12 + `TCDS Phase A` 2/2); authorize merge to `main`, Linux container build, and controlled deployment to `srv2146360` (preserving `sysadmin`, MFA, `APP_KEY`, DB data, and security contracts). |
| `ENG-02` | **Live Caddy HTTP/3 configuration (`Caddyfile`)** | Empirical testing proved normal Windows Chromium upgrades cleanly from `h2` -> `h3` (`248–664 ms`, 0 stalls; prior stall was uncached 2.59 MB logo download, now reduced 96.7% to 88.1 KB). Keep HTTP/3 enabled by default, OR apply optional reversible `servers { protocols h1 h2 }` if consistent lower WAN TTFB (`~100 ms`) is preferred over `h3` (`~210–636 ms`). |
| `ENG-03` | **VPS cron / scheduler activation for `work-requests:send-due-reminders`** | Laravel scheduler is wired in `routes/console.php` (`hourly`, `Asia/Manila`, `withoutOverlapping`). Decide whether to add a non-root container/host cron invoking `docker exec -u 33:33 devtestportal-app-1 php artisan schedule:run` during controlled deployment. |
| `ENG-04` | **Deferred modules & held boundaries** | Confirm Chat Room (`/messages` HTTP 403 hold), unverified Correspondence mutations (`DenyUnverifiedCorrespondenceMutations`), and historical PRs `#73`–`#78` remain out of scope for this Phase 0 pilot release candidate. |
| `ENG-05` | **Upstream Composer security advisories (`composer audit --locked`)** | **RESOLVED** under Engineer Final Pilot Release Qualification directive in `8e4135961b1750154d784d90cae9b917f681f15a`: minimal `composer.lock`-only refresh (`composer.json` untouched; 7 upgrades + 1 transitive polyfill: `guzzlehttp/guzzle` 8.0.2→8.7.0, `guzzlehttp/promises` 3.0.1→3.2.0, `guzzlehttp/psr7` 3.0.0→3.6.1, `laravel/framework` 13.44.1→13.46.0, `laravel/pint` 1.30.5→1.32.3, `league/commonmark` 2.10.2→2.10.12, `nesbot/carbon` 3.13.2→3.15.2, `symfony/polyfill-time` 1.42.0). `composer audit --locked`, `--no-dev`, 14/14 dependency security regressions, and all 12/12 hosted `Protected PG16` jobs now PASS. |

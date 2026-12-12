# ONE TALIBON — Antigravity UAT & Remediation Checkpoint Report (12 December 2026 PHT)

- **Owning issue:** `Project-Intra-Smithy/engineering-hub#197` (Takeover START `#7654306404`, paired memory `4f166cbc302d9a24d6a55a105ed9f000ee491d50`)
- **Governance:** OperationForge `86238cd6eb86aafa9477535014fab3e46a5573c7` (`L1_SUPERVISED`), Ponytail full, `kirion-core` / `kirion-cognition` / `kirion-qa` / `kirion-runtime`
- **Disposition:** Engineering UAT & candidate-fix checkpoint. **Human UAT acceptance remains `0/21`** — no self-awarded human, Siris, or municipal acceptance; no live VPS image deployment performed; no database reset; `sysadmin` credentials/MFA/`APP_KEY`/security contracts preserved intact.

## 1. Verified Source & Live Runtime Provenance (`FACT`)

- **Live HTTPS target:** `https://devtestportal.talibonbohol.com`
- **Live container image:** `sha256:15b4edf592a47e861b58d165c6f0392aa6b5af8b9a03594afd2192662fc06f44` (`one-talibon-runtime:a142289ff6a2`)
- **Verified source commit:** `a142289ff6a2a7ce7ee773baefe1f1b955b96061` (`origin/main`)
  - Confirmed via VPS build receipt `/root/one-talibon-operations-r1/linux-build-receipt-a142289ff6a2a7ce7ee773baefe1f1b955b96061.json` (`source_sha: a142289ff6a2a7ce7ee773baefe1f1b955b96061`), clean VPS checkout `/root/one-talibon-operations-r1/source-git-a142289ff6a2`, and identical SHA-256 hashes between live `devtestportal-app-1` and `origin/main` across 5 files (`OfficeDirectoryCatalog.php`, `Departments/Index.tsx`, `routes/web.php`, `composer.json`, `package.json`).
- **Host postflight (`postflight-20261212.json`):** `app` healthy (`33:33`, rootfs read-only, 0 restarts), `db` healthy (68 migrations, 1 installer registry row, 0 elevated managed roles), `caddy` running, `issues: []`, `tls_login_http: 200`.
- **Current staging accounts (4 active, all MFA enrolled):**
  1. `sysadmin` (`system_admin`, ADMIN) — preserved unchanged
  2. `uat_planning_head` (`department_head`, MPDO) — preserved unchanged
  3. `uat_engineering_head` (`department_head`, ENG) — preserved unchanged
  4. `uat_eng_staff` (`department_staff`, ENG) — newly registered, activated, MFA-enrolled, and recovery-tested through real browser UI; credentials stored strictly in owner-only local private custody (`C:/Users/arane/.codex/private/one-talibon/uat-eng-staff-20261212.json`, never committed).

## 2. Office Directory Copy Defect — Candidate Fix Prepared (`TESTED`, Live Image Preserved)

- **Live observation (`RUNTIME_OBSERVED`):** On live image `15b4edf592a4` (`a142289f`), `/departments?view=directory` still renders `"Records access unavailable — authority pending — office enrollment pending"` on active, routable `MPDO` and `ENG` cards (`screenshots/04-live-office-directory-defect-desktop.png`).
- **Candidate branch:** `fix/office-directory-enrollment-status` @ `6023364720a7c59e2c5a44ad1247e37c7b956780` (Draft PR `#88`: `https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/88`)
- **Changed files (2):**
  - `resources/js/pages/Departments/Index.tsx` — added `directoryRecordsUnavailableLabel(entry)`:
    - `entry.routable === true`: `"Office enrolled and routable · Records access unavailable — authority pending"`
    - `entry.backingDepartmentCode && !entry.routable`: `"Office enrolled (routing inactive) · Records access unavailable — authority pending"`
    - unenrolled: `"Records access unavailable — authority pending — office enrollment pending"`
    - `safeRecordsHref` unchanged; zero Records access granted.
  - `tests/Frontend/office-directory-status.test.mjs` — 3 unit assertions covering all states and confirming `safeRecordsHref` remains `null`.
- **Executed local validations (all exit 0):**
  - `npm run test:contracts` — **132/132 PASS**
  - `npm run test:ux` — **9/9 PASS** (real headless Chromium at 320/390/768/1024/1440px)
  - `npm run types:check` — **PASS**
  - `npm run types:preview` — **PASS**
  - `npm run build` & `npm run build:preview` — **PASS**
- **Deployment boundary:** Live VPS image `sha256:15b4edf592a4` was intentionally preserved untouched pending Engineer KIRCH review and release authorization for Draft PR `#88`.

## 3. Phase 0 UAT 21-Item Checklist — Factual Technical Evidence (Human Acceptance: `0/21`)

All browser checks ran in real headless Chromium `140.0.7339.186` against live `https://devtestportal.talibonbohol.com`. Local screenshots (22 PNGs) are preserved at `C:/dev/TAL/artifacts/OT-VPS-ARCHITECTURE-R1/antigravity-uat-20261212/screenshots/`.

| # | Checklist Item | Technical Status | Directly Observed Evidence / Findings / Remaining Work |
|---|---|---|---|
| 1 | Employee login/logout | `RUNTIME_OBSERVED` | Browser login + TOTP MFA + UI Sign out + post-logout `/dashboard` -> `/login` redirect verified for all 4 roles (`sysadmin`, `uat_planning_head`, `uat_engineering_head`, `uat_eng_staff`). Wrong-password attempt rejected on `/login` with alert and `auth.login.failed` audit row. |
| 2 | Role-based permissions | `RUNTIME_OBSERVED` | Cross-role checks across `system_admin`, `department_head`, and `department_staff`: non-admins denied `/admin` (403), `/audit` (403), `/messages` (403 hold); `department_staff` denied `/my-department` (403) and denied closing work request (403); duplicate close denied (403). Mayor/HR/Legislative roles not provisioned/tested yet. |
| 3 | Administrator account | `RUNTIME_OBSERVED` | `sysadmin` browser sign-in, Accounts & Access Desktop/Mobile inspection, employee registration, invitation issuance, suspend/reactivate, recovery issuance, and Audit UI verified; original `sysadmin` password and MFA preserved untouched. |
| 4 | Password reset/recovery | `RUNTIME_OBSERVED` | Tested strictly on synthetic non-admin `uat_eng_staff` (never `sysadmin`): browser self-service password change (`/security/account` -> `PUT /security/password`), admin Suspend/Reactivate, admin Recovery code issuance (`POST /admin/accounts/4/recovery`), one-time code redemption at `/activate-account`, fresh browser MFA enrollment, one-time code replay rejection, and re-login with updated credentials. |
| 5 | Create/submit request | `RUNTIME_OBSERVED` | `uat_planning_head` created `TAL-2026-000002` via real browser form `/transactions/create` (category, type, "For Information", Receiving Office combobox -> Engineering, High priority, target date, subject/details, manual PDF upload). |
| 6 | Receiving-office routing | `RUNTIME_OBSERVED` | Browser UI roundtrip on `TAL-2026-000002`: MPDO submit -> ENG -> ENG return to MPDO -> MPDO forward to ENG -> ENG close. Persisted offices, statuses, and 7 events verified. |
| 7 | Personnel assignment | `RUNTIME_OBSERVED` | ENG head assigned `TAL-2026-000002` to browser-registered `uat_eng_staff` via `Assign responsible employee` dropdown; staff confirmed visibility on `/transactions/2` and assignment persisted in routing history and audit log. |
| 8 | Approval/return | `PARTIAL` (`RUNTIME_OBSERVED` return / `NOT_RUN` Mayor approval) | Browser `Return to Origin` with remarks and attached review PDF verified on `TAL-2026-000002`. Formal Mayor `Approve`/`Disapprove` (`canMayorDecision`) was not exercised because no Mayor's Office pilot account/LGU approval authority is authorized. |
| 9 | Status/progress | `RUNTIME_OBSERVED` | Status badges, live polling indicator (`Updates current`), active office count transitions (`1 -> 0`), and all 7 event transitions rendered cleanly in browser UI (`screenshots/10-eng-tx-closed-history-desktop.png`). |
| 10 | Supporting uploads | `RUNTIME_OBSERVED` | Two genuine manual PDF uploads via browser `<input type="file">`: `uat-supporting-brief.pdf` (647 B) on creation and `uat-review-note.pdf` (649 B) on return transition, plus generated `work-request-completion.pdf` (964 B). All downloaded HTTP 200 with valid `%PDF-` bytes and matching SHA-256; guest downloads denied (302 to `/login`). |
| 11 | Completion/closure | `RUNTIME_OBSERVED` | Receiving-office ENG head closed `TAL-2026-000002` via browser `Close Work Request` button; 2nd N03 terminal custody receipt persisted (`terminal_receipts: 2`), completion PDF persisted, duplicate close denied (403), staff close denied (403). |
| 12 | Office/employee dashboards | `RUNTIME_OBSERVED` | Inspected `/dashboard`, `/my-department`, `/my-tasks`, `/departments?view=directory` in browser across `sysadmin`, `uat_planning_head`, `uat_engineering_head`, and `uat_eng_staff`. Verified `Active Office Work: 1 (Across 1 office staff)` while active and `0` after closure. |
| 13 | Pending/overdue | `PARTIAL` (`RUNTIME_OBSERVED` active/pending / `NOT_RUN` past-due overdue row) | Verified active queue (`Incoming Office Work: 1`, `Staff Workload: 1`) and `Overdue` empty state (`0`) on `/transactions?view=overdue`, Dashboard, and `overdue-action-required` report. **Finding:** `StoreWorkRequestRequest` enforces `due_at >= today` (`after_or_equal:today`), and today's target date is not yet overdue prior to midnight; testing a non-zero overdue row requires letting a synthetic active request pass its target date or an authorized staging fixture. |
| 14 | History/audit | `RUNTIME_OBSERVED` | All 7 append-only routing events verified visually on `/transactions/2`. `/audit` verified on Desktop and Mobile as `sysadmin` (`102` events in 24h, `2` denied, `4` actors), showing auth, employee registration, activation, recovery, document upload/download, and transaction events. |
| 15 | Notifications/reminders | `PARTIAL` (`RUNTIME_OBSERVED` in-app feed / `CODE_INSPECTED` timed reminders absent) | In-app notification rail (`Official Memoranda & Updates`) visibly displayed `TAL-2026-000002` arrivals; `/notifications/feed` returned 6 ENG / 4 MPDO / 3 Staff items; `POST /notifications/{id}/read` returned HTTP 200 and decremented unread count `6 -> 5`. **Finding (`CODE_INSPECTED`):** `routes/console.php` contains no scheduled/timed reminder jobs; automated timed reminders are not implemented in `a142289f`. |
| 16 | Reports | `RUNTIME_OBSERVED` | Verified all 6 report views (`office-workload`, `transaction-aging`, `completed-work`, `overdue-action-required`, `correspondence-status`, `document-movement`) in browser and downloaded valid `text/csv; charset=UTF-8` exports (HTTP 200) for all 6. Completed Work visibly listed both `TAL-2026-000002` and `TAL-2026-000001`. |
| 17 | Mobile compatibility | `RUNTIME_OBSERVED` | Tested 8 key screens at `390x844` (Login, ENG Dashboard, Work Requests, Request Detail, Reports, Directory, Sysadmin Audit, Sysadmin Admin): **0 horizontal overflow (`overflowPx: 0`)**, **0 broken images**, **0 JS page errors**, crisp bottom tab navigation. |
| 18 | Desktop compatibility | `RUNTIME_OBSERVED` | Tested multi-role screens at `1440x900` across all 4 roles: **0 horizontal overflow**, **0 broken images**, **0 JS page errors**, skip links and `<main>` landmarks present on every inspected route. |
| 19 | Loading/responsiveness | `RUNTIME_OBSERVED` (engineering timings; not SLA acceptance) | Warm HTTP/2 authenticated page loads measured **129–369 ms TTFB / 171–433 ms load** across dashboards, queues, reports, and directory (`/audit` initial load 1,594 ms TTFB). **Performance findings:** (a) `/brand/municipal.logo.png` is an uncompressed **2.55 MB** PNG, slowing cold uncached `/login` loads; (b) Caddy advertises HTTP/3 (`alt-svc: h3`), which caused intermittent 30s QUIC stalls on fresh Windows Chromium contexts until `--disable-quic` was set; (c) rapid multi-page navigation triggered two HTTP `429` console errors on background polling (`throttle:60,1`). |
| 20 | Privacy/security | `RUNTIME_OBSERVED` | Verified TLS + HSTS (`max-age=31536000`), `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, session cookie `Secure + HttpOnly + SameSite=Lax`, guest 302 denials on all protected routes/downloads, MFA enforcement, role 403 denials, `/messages` 403 hold, read-only app rootfs (`33:33`), 0 elevated managed DB roles. **Finding:** No `Content-Security-Policy` response header is emitted on `/login`. |
| 21 | User-friendly interface | `OPEN` (human evaluation pending) | Clean visual hierarchy, skip links, landmarks, and zero layout clipping across desktop/mobile. Open items for Engineer/human UAT: (a) deploy Office Directory copy fix (Draft PR `#88`) after review; (b) optimize 2.55 MB `/brand/municipal.logo.png`; (c) note synthetic bracketed names (`[UAT PILOT] ...`) truncate at first space in `"Good evening, [UAT"` greeting (cosmetic on synthetic fixture naming only). |

## 4. Next Safe Engineer Actions

1. Review Draft PR `#88` (`fix/office-directory-enrollment-status` @ `6023364720a7c59e2c5a44ad1247e37c7b956780`) and authorize merge/rebuild/deployment if desired to resolve the live Office Directory copy finding.
2. Decide whether to address the secondary findings discovered during UAT before human/LGU UAT sign-off:
   - Compress `/brand/municipal.logo.png` (2.55 MB -> ~30–80 KB WebP/PNG) and check Caddy HTTP/3 QUIC behavior for Windows clients;
   - Add a `Content-Security-Policy` header;
   - Confirm whether timed/scheduled overdue reminders (Item 15) and Mayor's Office approval pilot (Item 8) are in scope for Phase 0 UAT.
3. Conduct human UAT acceptance with LGU/Engineer evaluators (human checklist remains `0/21`).

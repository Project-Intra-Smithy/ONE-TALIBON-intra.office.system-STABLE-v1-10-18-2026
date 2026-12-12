# ONE TALIBON — Antigravity takeover, 12 December 2026 PHT

## Authority and disposition

Engineer KIRCH explicitly requested: “have antigravity continue this please, including the checklist and all ... credentials ... give it full authority”. Antigravity is the requested next executor for this existing ONE TALIBON staging/UAT mission. Continue setup, resolve findings, run the checklist, preserve evidence, and report actual outcomes. This is a takeover checkpoint, not independent UAT acceptance. No additional reset is required. Keep the present administrator and credentials, APP_KEY, security contracts and unrelated VPS services intact. Credentials are supplied in the owner-only local package below, never repository/GitHub content. Do not activate Siris or declare municipal acceptance on the strength of these engineering checks.

## Current operational facts

- HTTPS: https://devtestportal.talibonbohol.com . Verified live through authenticated HTTP and local interactive Chrome.
- VPS: `root@201.18.222.47`, host `srv2146360`. Existing key `C:/Users/arane/.ssh/clubsuite_codex_deploy`; strict host-key checking works. No VPS password is needed with this key.
- Local active working root: `C:/dev/TAL`; operator artifacts: `C:/dev/TAL/artifacts/OT-VPS-ARCHITECTURE-R1`.
- Evidence checkout: `C:/dev/TAL/ot-persistent-r4-evidence`, branch `evidence/ot-persistent-r4-d55228cb`. Evidence only; it is not a current application source checkout.
- VPS active Compose/configuration: `/opt/devtestportal/infra/compose.yaml`; private environment `/opt/devtestportal/infra/private/app.env`; operator scripts/receipts/private fixture custody `/root/one-talibon-operations-r1`.
- Containers: `devtestportal-app-1`, `devtestportal-db-1`, `devtestportal-caddy-1`.
- Actual live image: `sha256:15b4edf592a47e861b58d165c6f0392aa6b5af8b9a03594afd2192662fc06f44`. Do not use November PR83/PR84 image pins as the present runtime. Live image's exact source commit has not been freshly established by this executor. Last remote main observed `a142289ff6a2a7ce7ee773baefe1f1b955b96061`; main is not proof of deployed-image provenance.
- Local `ot-vps-custody-apache-01` HEAD is historical `230e8241576b74e3340c5a155199ba77a4daba61`; do not deploy it or assume it matches live. Recover a verified current source checkout before any correction/build.
- PostgreSQL database `one_talibon_iam_20261110235520`; 68 migration rows, one permanent installation registry row retained. Managed runtime roles have zero elevated role attributes. App runs `33:33`, root filesystem read-only. TLS verify-full/SCRAM/private database topology retained.
- Last host health: app/database healthy, Caddy running, issues empty. Read-only postflight receipt included. No rebuild, source edit, host configuration edit, schema alteration or new deployment in this pilot package.

## What happened before this checkpoint

1. November staging work established persistent PostgreSQL installation, isolated application roles, private custody broker, Caddy HTTPS, read-only/non-root application runtime, host health monitoring and reproducible operations artifacts. Historical evidence is under the existing operational evidence/memory tree. Do not repeat acceptance claims or use old account counts as current facts.
2. Engineer subsequently explicitly authorized replacing all synthetic data including the old administrator. The reset actually completed on 12 December: 94 application tables cleared within the authorized boundary, 68-row migration ledger/permanent registry retained, protected security contract fingerprint unchanged, linked synthetic files/sessions/cache cleared, custody genesis reinitialized. A new `sysadmin` was created; owner enrolled MFA and signed in. See `.forge/evidence/ot-vps-operational-qa-r1/synthetic-reset-20261212/` and paired reset completion7653650745 / evidence e76edb0fd15a27ff49a2d5eeb537d397bc992b23. Do not reset again or use November passwords.
3. Nairis's setup report then correctly found only System Administration enrolled and no eligible employees. Human checklist remained0/21. Paired pilot START7653920949 / memory2626e4ece0b67f72dbbea8837d15366d183d82ef authorized bounded pilot preparation.
4. Added only canonical MPDO(id2) and ENG(id3), both active/routable; existing ADMIN(id1) retained. Added two clearly synthetic employees and department-head accounts with unique private passwords and valid MFA enrollment. This was guarded offline fixture provisioning with truthful operator audit entries, not proof of browser employee registration/activation.
5. Real HTTPS password+TOTP sessions as both pilot heads created exactly one request `TAL-2026-000001` (id1). Sequence: submitted → assign Engineering → for_review → returned to Planning → forwarded Engineering → reassigned → for_review → closed. Eight history events; corresponding audit actions persisted. Closing is a receiving-office department-head action for “For Information”; do not invent origin-office closure authority.
6. Both office dashboards show0 active /1 recently completed and the closed request. Notification feeds returned2 Planning /4 Engineering items. A second close returned403 and added no event. One custody terminal receipt and one genuine completion PDF persisted. Both pilot offices downloaded identical971-byte PDF; guest download denied. These are technical smoke results, not broad UAT PASS.
7. Local interactive Chrome administrator session visibly confirmed3 active accounts,3 MFA enrolled,3 employees,3 active offices, both offices selectable in employee registration. No eligible employees remains expected because all3 employees already have accounts.

## Current accounts/data

Exactly3 users: `sysadmin` system_admin(id1), `uat_planning_head` department_head(id2/employee2/MPDO2), `uat_engineering_head` department_head(id3/employee3/ENG3). All active/MFA enrolled. Exactly3 offices and3 employees; one closed synthetic work request,8 history events,one completion document,one terminal receipt. Old21 accounts/old QA fixtures were removed by the authorized reset, not retained inactive. Further authentication verification adds audit rows normally.

## Private access — complete retained custody

Owner-only entry point: `C:/Users/arane/.codex/private/one-talibon/ANTIGRAVITY-PRIVATE-HANDOFF-20261212.md`.
It includes the current administrator username/password/current MFA secret; both pilot usernames/passwords/TOTP secrets; exact SSH command/key location; complete live app/database/proxy environment exports and mount locations; all retained old credential files clearly marked obsolete. Recovery codes are hashed and cannot be recovered as plaintext; do not claim otherwise. No credentials were rotated for this handoff. Do not commit private files, paste secrets into issue comments, or log secret environment values.

## Known findings / immediate next steps

1. **Misleading Office Directory status remains**: MPDO/Engineering still display “Records access unavailable — authority pending — office enrollment pending” despite successful enrollment/routing. Existing frontend renders this fallback whenever `recordsHref` is null; catalog intentionally supplies null to avoid granting records authority. Distinguish enrolled/routable office status from separate records-access authority. Fix copy/conditional display in verified current source with appropriate bounded validation; never grant records access just to hide the label. Local historical references: `resources/js/pages/Departments/Index.tsx:224`, `app/Services/OfficeDirectoryCatalog.php`. Verify against actual current source first.
2. Complete actual browser pilot sign-ins and UI workflow checks. Automated HTTPS sessions passed, but the roundtrip was not performed through browser form controls. Administrator browser inspection passed. Browser security rejected opening the local private credential HTML (file URL); no workaround attempted. Native/owner-assisted existing credential entry is available; do not claim browser pilot PASS yet.
3. Test supported employee registration, one-time activation and recovery separately; current fixtures were offline provisioning. Current2 pilot employees already have accounts, so Add user eligibility empty is expected. Avoid duplicate personnel.
4. Verify current source/image provenance before any application correction or deployment. Preserve the known-good current runtime until a tested replacement is authorized through existing project policy.
5. Complete the21-item checklist below, record item-level evidence/failures, then return to Engineer. User asked Antigravity to own continuation. Historical maps/Drive discovery is not completed or imported by this package; after reset, do not assume old imported records remain. No official municipal data or authority was invented.

## Phase0 UAT checklist — human acceptance0/21

Every item remains open for human UAT; technical coverage is listed separately to prevent inflated acceptance.

| # | Item | Existing technical evidence / remaining work |
|---|---|---|
|1|Employee login/logout|Pilot password+TOTP HTTPS and logout passed; browser user exercise pending.|
|2|Role-based permissions|Two department heads worked; duplicate closure403/guest document denial passed; broader cross-role matrix pending.|
|3|Administrator account|Owner signed in; Chrome Accounts & Access inspected; preserve current credentials/MFA.|
|4|Password reset/recovery|Not tested in this package; do not reset administrator for convenience.|
|5|Create/submit request|One actual HTTPS request passed; browser form exercise pending.|
|6|Receiving-office routing|MPDO→ENG→MPDO→ENG passed with persisted office/status/history.|
|7|Personnel assignment|Engineering head assigned twice; actual workflow/audit persisted.|
|8|Approval/return|Return passed; approval authority/signature not tested or invented.|
|9|Status/progress|Eight event checkpoints and dashboard snapshots passed; browser presentation pending.|
|10|Supporting uploads|Generated completion PDF download/access passed; manual supporting-file upload not tested.|
|11|Completion/closure|Actual receiving-head N03 close,one receipt/PDF; duplicate close403.|
|12|Office/employee dashboards|Both office dashboard projections validated after handoffs; UI review and other employee roles pending.|
|13|Pending/overdue|Active counts observed during flow; overdue scenario not tested.|
|14|History/audit|Eight ordered events plus persisted transaction audit actions; browser audit/history rendering pending.|
|15|Notifications/reminders|Authenticated feeds returned2/4 items; UI and timed reminders pending.|
|16|Reports|Not tested.|
|17|Mobile compatibility|Not tested.|
|18|Desktop compatibility|Admin Chrome screens checked; full multi-role UI not tested.|
|19|Loading/responsiveness|HTTPS responsive during checks; no measured performance acceptance.|
|20|Privacy/security|MFA, guest PDF denial, duplicate-close denial and runtime-role posture checked; broader UAT privacy cases pending.|
|21|User-friendly interface|Human evaluation pending; misleading directory label is an open finding.|

## Evidence / resume procedure

Evidence files in sibling directory: guarded setup script/runner/redacted receipt, `pilot-roundtrip.py`, sanitized `pilot-roundtrip-receipt.json`, read-only `pilot-handoff-postflight.py/json`. Private exporter contains no literal credentials, but its output is private. Never publish its output.

First read this handoff and private package; recover current project AGENTS/memory/source/runtime without resetting or re-running fixture setup. Follow global OperationForge86238cd6eb86aafa9477535014fab3e46a5573c7 and applicable Ponytail full. Keep work in ONE TALIBON authorized records, paired issue/repository START/checkpoints/CLOSE. Run `ssh -o BatchMode=yes -o StrictHostKeyChecking=yes -i C:/Users/arane/.ssh/clubsuite_codex_deploy root@201.18.222.47` for authorized custody. User's takeover request hands continuation to Antigravity; Codex does not claim Antigravity has actually started or accepted the work.

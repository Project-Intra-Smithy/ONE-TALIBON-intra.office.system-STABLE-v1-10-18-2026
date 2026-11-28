# OT-VPS-CUSTODY-APACHE-01 — Antigravity Execution Return

**Authority:** Engineer KIRCH (`engineering-hub#197` comments `7242602266`, `7242607562`, `7241914814`)  
**Executor:** Antigravity Software Factory (OperationForge `0e8765de6e0e87ea9b4503714f08fa650e1a79c6`, Ponytail full)  
**Target Host:** `srv2146360` (`https://devtestportal.talibonbohol.com`)

## 1. Exact Deployed Identity & Artifact Provenance

| Item | Exact Value |
|---|---|
| Hotfix branch / PR | `hotfix/ot-vps-custody-apache-01` / [PR #84](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/84) |
| Source commit (parent PR83 `51b9b948...`) | `06a0ff154a163a8a8b9c91bc3d52171df92595d2` |
| Source tree | `737203688062c1cee79630180102432bd3542a81` |
| Production 7989-file manifest SHA-256 | `0d89e4ae421c4a9d38ba36e01f04c5113cf47e9bf4ba2f9281a1a17d871749fd` |
| Trusted launcher SHA-256 (unchanged) | `800849047fe4ea4cd5cf26f1308fe7aa42046642dba1ad82d6b081a724e1bef1` |
| Running app image (`one-talibon-runtime:06a0ff154a16`) | `sha256:8fe2f62f91652dac62b6f3272365db3829340698e8b0d449b0d378cb6e81b14e` |
| Previous PR83 image (retained separately) | `sha256:66cc86a9c2590d7a1ae93d93a0e91df5f7963186bedbc1bc3a129c078e7b1c40` |
| Runtime binary pins (unchanged from PR83) | `/usr/local/bin/php` `2db184c5...`, `/usr/bin/python3.11` `9bee109d...`, `one-talibon-runtime.ini` `d57572ae...`, `libpq.so.5` `9d4cc386...` |
| Installed DB ledger / registry (unchanged) | 68 migrations / 1 `deployment_control.installations` row |
| Remote `main` (unchanged; blocked by protection) | `f5a74a7b648855be94809cac5ec56b60837cbf8c` |

## 2. Minimal Fix & Independent Delta Acceptance

- **Scope (3 files, +128/-2):** `app/Services/Custody/Broker/ProcessStorageBrokerClient.php`, `config/legacy_custody.php`, `tests/Feature/LegacyCustodyK3BrokerIsolationTest.php`. Zero DB, migration, installer, or registry changes.
- **Root cause reproduced under real Apache (`apache2handler`, `PHP_BINARY=""`):** PR83 image threw `ValueError: First element must contain a non-empty program name` at `ProcessStorageBrokerClient.php:178`.
- **Fix verified:**
  - Windows CLI PHPUnit `LegacyCustodyK3BrokerIsolationTest`: **6 tests, 121 assertions PASS**; Pint **PASS**.
  - GitHub Actions `Traceability Core broker` (Linux PG16, run `46169708251`): **PASS**.
  - Real Apache (`apache2handler`, `PHP_BINARY=""`) probe on built replacement image `sha256:8fe2f62f...`: default (`PHP_BINDIR/php`), explicit (`/usr/local/bin/php`), `stageWrite`/`readGeneration`/`closeFence` **PASS** (`separate_pid: true`, `backend_kind: local_broker_v1`); hostile values (`php`, `/bin/sh`, `""`, `/usr/local/bin/php-missing`) all fail closed with `CustodyViolationException`.
  - Independent Delta Review (subagent `57b411f4-f70e-44a1-82f3-d65a2391259f`): **APPROVED**.

## 3. VPS Deployment, Reconciliation & Verification

- **Deployment:** Replaced `app` image under exclusive lock (`/run/lock/one-talibon-operations.lock`), Caddy 503 maintenance, health timer paused/restored. Set `LEGACY_CUSTODY_PHP_BINARY=/usr/local/bin/php` in `/opt/devtestportal/infra/private/app.env` (0600). `db` and `caddy` untouched; DB installer not rerun; original PR83 package and `deployment-installation.json` preserved.
- **Retained Work Request 198 reconciliation:** Invoked `LegacyCustodyReconciler::reconcile('a0467675-5676-4f01-a695-22252ee12277')` as `n03_reconcile` with real separate-process broker `closeFence(fenceNo: 2)` -> signed `BrokerCloseAck` (`ack:7eea1b31-e87d-4271-99e8-3af7a06c7a0d`), gate `CLOSED:2`, terminal receipt `698b9df1-0ce9-4381-a0ca-798736a946b5` (`ABORTED`), Work Request 198 preserved at `for_review`. Restored `WORK_REQUEST_N03_EPOCH=1`.
- **Live VPS postflight (`postflight-hotfix-06a0ff15-receipt.json`):** `app` healthy, read-only root, uid `33:33`, `APP_KEY` preserved, 68 migrations, 1 installation row, 21 total users / 1 active (original Kirjane with MFA + employee1/office2) / 20 inactive preserved, live broker root attestation `PASS` (`namespace_id: 67932bb3-377e-4440-86e0-a48145c53c41`), served JS/CSS hashes verified, HTTPS `/login` 200, unauthenticated `/transactions/198` 302, `one-talibon-health.timer` active, `health.json` `issues: []`.
- **Disposable end-to-end real-Apache + PG16 + N03 rehearsal (exact deployed image `sha256:8fe2f62f...`, `LEGACY_CUSTODY_PHP_BINARY` unset):** Installed via `verified-install.py` (68 migrations, all 9 roles, verified TLS). Receiving Planning Head (with TOTP MFA) closed Work Request via real Apache HTTP -> `302` -> `status: closed` (`operations: 1, generations: 1, command_results: 1, terminal_receipts_committed: 1`); same-actor PDF egress `200` (`%PDF-`, sha256 `e545101cf884d354133a95e7cb7211c3c16f2ea6596ad7670620270ffded946d`); replay close denied `403`; unrelated-office download denied `404`; guest download redirected `302`.

## 4. Genuine Evidenced Blockers / Remaining Operational Prerequisites

1. **`main` promotion blocked by enforced GitHub branch protection on PR #84 (not bypassed):**
   - `required_pull_request_reviews`: `required_approving_review_count: 1`, `require_last_push_approval: true`, `enforce_admins: true` -> `REVIEW_REQUIRED` (author `Kirch-Nairu` cannot self-approve).
   - `required_status_checks` (`strict: true`): `canonical-runtime` **PASS** and `presentation` **PASS** (run `46169308534`), but `Traceability Core aggregate gate` is blocked because `functional-completion-pg16.yml` (run `46169311618`) enforces `scripts/ci/verify-persistent-successor.py`'s older `ot-persistent-deployment-r4` file allowlist (which rejects PR83 + hotfix paths), and `operationforge-traceability-core-validation.yml` (run `46169708251`) passed `Traceability Core broker` but failed older pre-PR83 schema-provision jobs.
2. **Live VPS role-based close smoke & `REGISTRY_V1` watermark prerequisite:**
   - Per account preservation order `7242019755`/`7242602266`, all 20 non-owner accounts remain inactive (no reactivation, no new QA users). Kirjane (`system_admin`, dept 2) is not authorized by `TransactionPolicy::close` to close Work Request 198 (`can_close_198: false`), so role-based close verification was executed in a full disposable rehearsal instead of mutating live accounts.
   - `/var/lib/one-talibon/custody/authority/` on the live VPS currently has no initialized `watermark.ndjson` checkpoint (prior `authorize-qa-custody.py` only registered the namespace). `REGISTRY_V1` document downloads on the live VPS will fail closed with `404` until a genesis `ExternalWatermarkAuthority` checkpoint is sealed for namespace `67932bb3-377e-4440-86e0-a48145c53c41`.

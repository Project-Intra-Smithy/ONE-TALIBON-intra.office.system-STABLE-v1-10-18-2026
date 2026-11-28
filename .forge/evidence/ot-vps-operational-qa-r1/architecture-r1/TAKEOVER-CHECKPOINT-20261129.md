# Engineer takeover checkpoint — ONE TALIBON VPS / 29 November 2026 PHT

**Owner:** Engineer KIRCH. **Reporting executor:** Codex, sole authorized VPS deployment executor. **Disposition:** mutations stopped at owner's explicit takeover request. This is a handoff, not a mission acceptance/close. OperationForge `0e8765de6e0e87ea9b4503714f08fa650e1a79c6` and Ponytail full applied. Read this checkpoint before historical predeployment paragraphs.

## 1. Exact position now

Existing private host https://devtestportal.talibonbohol.com is running the accepted PR83 application. Current fresh read-only VPS checks: hostname `srv2146360`; app and PostgreSQL healthy; Caddy running; health timer active. No alternate deployed stack was introduced. Main has not been promoted. The Apache custody broker defect remains contained and unresolved. Leaflet/maps investigation, web discovery, Drive search and real Talibon data import have **not started**.

**Fresh account readback at handoff:**21 total, **1 active (original Kirjane)**,20 inactive. Original14 others:11 deactivated+3 suspended. Six new QA accounts22..27:all suspended. Totals9 suspended/11 deactivated/0 physical deletions. All20 historical non-owner rows remain. This is supported access removal, not physical account deletion. The accepted application has no safe physical user-deletion endpoint; protected FK/audit/custody attribution must not be cascaded or rewritten.

Authorship precision: Codex's latest directly observed UI submissions suspended Budget24, Engineering22 and HR25. Last recorded UI state was the Legislative26 suspension dialog with reason filled but submission not recorded. The read-only server check now shows Legislative26, Mayor27 and Planning23 also suspended. The checkpoint asserts their **observed current state**, not an invented account of who submitted those remaining actions. Do not submit a stale dialog without re-reading its current target/state. No further browser mutation was attempted after the takeover request.

Kirjane was freshly verified privately as original user1, system_admin, active, MFA confirmed, employee1/office2. No credentials or MFA values are in this checkpoint. Password/MFA were reset earlier only under explicit owner direction, then owner enrolled fresh MFA and signed in privately. That new enrollment is the preservation baseline; no subsequent reset occurred.

## 2. Exact deployed release and governance

| Item | Exact current value |
|---|---|
| Source commit | `51b9b948c8d0df6ab24513bdc80883de673f1199` |
| Source tree | `8c1947a05665e14fcaa774ac8b7a391ea0b7c21d` |
| Production7989-file manifest | `a51604a649bc87dabb38279037e225965cc5bd6e828eecc4fc196646f5c196ea` |
| Running app image | `sha256:66cc86a9c2590d7a1ae93d93a0e91df5f7963186bedbc1bc3a129c078e7b1c40` |
| Trusted launcher | `800849047fe4ea4cd5cf26f1308fe7aa42046642dba1ad82d6b081a724e1bef1` |
| PostgreSQL image | `sha256:5264710be20f409750ac6dc4e5706dcef929c87e241605463f0f9aefa932a8d9` |
| Caddy image | `sha256:4c6e91c6ed0e2fa03efd5b44747b625fec79bc9cd06ac5235a779726618e530d` |
| Installed ledger / registry |68 migrations /1 installation row, last checked in final postflight |
| Remote main, rechecked at handoff | `f5a74a7b648855be94809cac5ec56b60837cbf8c` |
| Evidence branch before this checkpoint | `evidence/ot-persistent-r4-d55228cb` at `baa47dae325cbf55ff76945a0485f410fde5a4f5` |

Key authorities and evidence:
- [Final PR83 deployment authority7240871053](https://github.com/Project-Intra-Smithy/engineering-hub/issues/197#issuecomment-7240871053), paired88710ad5/7240876907; independent Nox APPROVED PR83 review6098431576. PR83 provenance closure preserved; no further general review requested.
- [Actual deployed return7241833525](https://github.com/Project-Intra-Smithy/engineering-hub/issues/197#issuecomment-7241833525), [paired evidence8eea0107/7241877887](https://github.com/Project-Intra-Smithy/engineering-hub/issues/197#issuecomment-7241877887). Complete architecture/runbooks/receipts at that commit.
- [Later bounded broker hotfix + conditional normal protected main promotion7241914814](https://github.com/Project-Intra-Smithy/engineering-hub/issues/197#issuecomment-7241914814), paireda1103edc/7241920128. This **already authorizes** the narrow Apache/CLI broker correction, affected qualification and independent delta/artifact acceptance, same-stack deployment, supported reservation reconciliation and subsequent normal protected main promotion. Historical statements that new owner authority is missing are superseded by this order. Codex has not yet implemented that hotfix or promoted main. No need to restart PR83 provenance/full DB qualification.
- [Latest account cleanup THEN map discovery START7242019755](https://github.com/Project-Intra-Smithy/engineering-hub/issues/197#issuecomment-7242019755), [pairedbaa47dae/7242043746](https://github.com/Project-Intra-Smithy/engineering-hub/issues/197#issuecomment-7242043746), based on direct Engineer chat instruction. Owner's takeover request now stops my execution.

## 3. Local working directories — exact paths

PowerShell command working directory: **`C:\dev\TAL`**. It is a workspace parent containing worktrees and operator artifacts, not itself the accepted source identity.

| Purpose | Local directory |
|---|---|
| Active operator scripts, private-operation wrappers, raw/redacted receipts and this handoff | `C:\dev\TAL\artifacts\OT-VPS-ARCHITECTURE-R1` |
| Active governance/evidence worktree (latest documentation writes) | `C:\dev\TAL\ot-persistent-r4-evidence` |
| Accepted deployed PR83 source worktree, frozen | `C:\dev\TAL\ot-vps-default-compat-r1` |
| Older accepted PR82 source worktree, historical | `C:\dev\TAL\ot-persistent-deployment-r4` |
| Published as-built/config/receipt/runbook directory within evidence worktree | `C:\dev\TAL\ot-persistent-r4-evidence\.forge\evidence\ot-vps-operational-qa-r1\architecture-r1` |
| Current account/map mission memory | `C:\dev\TAL\ot-persistent-r4-evidence\.forge\memory\OT-VPS-ACCOUNT-MAP-R2.md` |

PR83 tracked source is unchanged; only untracked `tests/Manual/__pycache__/` was present in its final status. No broker hotfix branch/worktree was created by Codex yet. Evidence worktree was clean atbaa47dae before creating this handoff. Do not infer current executable source from evidence branch HEAD.

**Private local custody (paths only, never publish contents):** `C:\Users\arane\.codex\private\one-talibon\`. Includes `admin-access-20261128.txt`, `qa-evaluator-credentials.json`, `qa-access.html`. QA credentials now correspond to suspended accounts and must not be described as usable evaluator access. Owner credentials/MFA must not be reset or printed. SSH identity location is `C:\Users\arane\.ssh\clubsuite_codex_deploy`; strict known-host verification is used. No passwords/private key bytes belong in GitHub or shell output.

OperationForge checkout: `C:\Users\arane\.gemini\antigravity\scratch\Operation-FORGE.kirion`, pinned0e8765de. Ponytail skill: `C:\Users\arane\.codex\plugins\cache\ponytail\ponytail\5.3.3\skills\ponytail\SKILL.md`.

## 4. VPS working directories and custody

SSH target root@201.18.222.47, verified host `srv2146360`. Noninteractive SSH default directory is `/root`; each remote Python script uses explicit absolute paths. There is **no persistent remote interactive shell session** held by Codex and no background deployment job intentionally left running.

| Purpose | VPS path / identity |
|---|---|
| **Active service configuration** | **`/opt/devtestportal/infra`** |
| Actual Compose authority | `/opt/devtestportal/infra/compose.yaml` (JSON valid for Compose) |
| Operator artifact/installer/evidence custody | **`/root/one-talibon-operations-r1`** |
| Retained accepted package | `/root/one-talibon-operations-r1/linux-package-51b9b948c8d0df6ab24513bdc80883de673f1199/` |
| Private installer inputs | `/root/one-talibon-operations-r1/deploy-inputs/` |
| Private original installer receipt | `/root/one-talibon-operations-r1/deployment-installation.json` |
| Runtime environment (private) | `/opt/devtestportal/infra/private/app.env` |
| PostgreSQL environment (private) | `/opt/devtestportal/infra/private/postgres.env` |
| Proxy and routing configuration | `/opt/devtestportal/infra/Caddyfile`, `/opt/devtestportal/infra/apache.conf` |
| PostgreSQL HBA / public CA trust | `/opt/devtestportal/infra/pg_hba.conf`, `/opt/devtestportal/infra/postgres-ca.crt` |
| Isolated broker/authority persistent root | `/var/lib/one-talibon/custody/`, mounted `/srv/one-talibon-custody` inside app |
| Health monitor/script/state | `/usr/local/sbin/one-talibon-health`, `/var/lib/one-talibon/health.json` |
| Maintenance mutation lock | `/run/lock/one-talibon-operations.lock` |
| Application in container | `/var/www/html` in `devtestportal-app-1`, image authoritative |
| PostgreSQL container | `devtestportal-db-1` |
| Proxy container | `devtestportal-caddy-1` |
| Existing PGDATA / private Laravel storage volumes | `devtestportal_db_data` / `devtestportal_iam_storage` |

**Important historical-path trap:** `/opt/devtestportal/current` still resolves to `/opt/devtestportal/releases/bf097d746836ef25a5988bfb081d22bb80122660`. It is historical, **not the active release authority**. Stable infra Compose+actual Docker image identify current release. Do not retarget that symlink and assume the running container changes.

DB target `one_talibon_iam_20261110235520`, existing cluster system identifier7706624208228905003. Offline bootstrap `one_talibon_app`, historical owner `ot_devtest_owner`, retired runtime `ot_devtest_runtime`. New distinct roles include `kirion_g1b_migrator`, `kirion_g1b_app`, `kirion_g1b_custody`, `n03_stage`, `n03_command`, `n03_reconcile`, `n03_reader`. Original installer registry remains bound to PR83 package. A later application-only hotfix must **not** rerun a mismatched package installer or edit registry/DB contracts.

## 5. Completed work — staging and infrastructure through deployment

1. Recovered historical host/source/operator custody, existing admin and target classification. Engineer confirmed all current data development/testing. Inspected supported persistent PG16 topology and preserved unrelated services/storage. PR82 admission found two known restrictive routine-default owners; bounded compatibility successor PR83 resolved supported admission without PUBLIC broadening, reset or catalog manipulation. Existing accepted DB/security contract preserved.
2. Implemented host baseline: existing SSH authorized keys retained, key-only root SSH, password/keyboard-interactive disabled; syntax/effective configuration and fresh SSH session checked. UFW default deny incoming with22/tcp,80/tcp,443/tcp+udp IPv4/IPv6. Existing Hostinger/Monarx, chrony, encrypted `/srv/kirjane`, retained databases/volumes preserved. Unattended security-update policy retained. Pending reboot marker not acted on.
3. Stabilized service config under `/opt/devtestportal/infra`, separate private env files/root0600; pinned images, no secrets in proxy. Caddy enforces private QA allowlist from actual remote peer; allowed HTTPS200/nonallowlisted403 checked. No unrestricted public rollout. Caddy process-failure restart verified. App/DB publish **no host ports**; only proxy80/443 is exposed. Docker forwarding remains Docker-managed, not falsely represented as UFW coverage.
4. Isolated PostgreSQL onto internal `one-talibon_database` network (app+DB); frontend `devtestportal_internal` app+Caddy. Retained stockPG16.15 and existing PGDATA. Added trusted private CA/server TLS, verify-full hostname validation, SCRAM socket/TCP, rejected plaintext TCP. Credential-safe bootstrap role logging panic/0 only; normal global/runtime error/-1 monitoring preserved. Wrong-password/plaintext checks passed. No global logging bypass.
5. Read-only uid33 web root, private writable existing storage, tmpfs `/tmp`/Apache state/release bootstrap cache, no-new-privileges, bounded service resources and logs. App2CPU/2GiB/256PIDs; DB2CPU/4GiB/256PIDs; proxy1CPU/256MiB/128PIDs. json-file logs10MiB×3. Minute systemd monitor checks services, port invariant, verified HTTPS/login, DBTLS, disk/memory and certificate renewal; local critical journal/failure route. External on-call/recovery remain separate production gates.
6. Retained original trusted build/package evidence and complete7989-file manifest/image comparison/binary/launcher witnesses. Published provenance-only closure; Nox independently approved. No accepted artifact rebuild during deployment. Completed laboratory qualification was not repeated on live DB. Historical Linux548 and focused Windows46 qualification remains source-specific evidence, not newly rerun acceptance.
7. Owner explicitly requested password/MFA reset; same original account/APP_KEY/employee-office preserved, sessions/recovery revoked, unique private password issued, owner privately signed in and enrolled fresh MFA. New enrolled state then preserved throughout installation/cutover.
8. Fresh actual-target preflight at54 migrations, cluster/OIDs/owners/defaults/absence of role collisions. Exclusive maintenance lock, Caddy503, health timer paused, old app stopped, zero other writer clients. Pinned isolated same-byte authenticated launcher/PHP/INI invoked persistent installer, not ordinary artisan migration. Installed68 ledger, complete role/security/registry/default postconditions passed; exact registered-package rerun passed. Independently retained registry receipt. Before/after user/employee/office row digests and APP_KEY preservation passed, without publishing sensitive fingerprints.
9. Deployed exact accepted image on **same stack** with distinct verified-TLS app and N03 role connections, secure cookies/debugfalse/mail-log/queue-sync. External Apache `FallbackResource /index.php` config enabled Laravel routes without editing frozen source. Exact served JS/CSS hashes matched image. Restored private HTTPS and health timer. No old incompatible app/schema rollback.
10. Supported account lifecycle first retired original14 nonowner access (physical0/new suspensions3/already inactive11). Separate authorized synthetic stage created6 QA roles,120 employees,97 requests,7 personal Tasks,3 draft plans,12 linked exact-decimal PPAs,3 draft map records,3 planning private-storage files,24 calendar entries,3 synthetic memoranda. No official signature/approval/boundary/appropriation claimed; memo recipients synthetic only. Fixtures remain in DB after subsequent account suspension; account removal request did **not** authorize deleting all linked records.
11. Genuine local Chrome admin/employee/Planning Head smoke: preserved MFA-assured admin lifecycle, employee fresh sign-in/Task create-start-complete/admin denial/logout, Planning Head password+mandatory TOTP boundary/direct-dashboard denial/scoped request review+event/logout. Complementary actual HTTPS+CSRF sessions checked all6 roles, required MFA, scoped pages, Task actions, admin403/logout. Linked HTTP planning data/attachment exact bytes, money6000.60, employee plan mutation403 checked. Planning cross-office eligible reads follow owner policy7203434407; attachment visibility labels must not be misread as historical cross-office denial policy.
12. Final real N03 closure uncovered installed Apache executable defect. Actual namespace registered from real separate-process broker attestation, then failure safely contained as below. No accepted source replacement yet. Latest owner instruction revoked all6 QA roles; fresh server readback now confirms only Kirjane active.

## 6. Exact unresolved blocker and safe containment

**OT-VPS-CUSTODY-APACHE-01:** permitted actual HTTPS close of synthetic cross-office Work Request198 (`For Information`, receiving Planning Head, `for_review`) returned500. Correlation `e414ea84-4192-44ff-bd24-72a5517a4ca4`; `ValueError: First element must contain a non-empty program name`, `app/Services/Custody/Broker/ProcessStorageBrokerClient.php:178` proc_open. Line151 defaults optional constructor PHP executable to `PHP_BINARY`; actual Apache path provides empty executable, while same image's CLI `/usr/local/bin/php` broker root attestation succeeds. Current provider supplies plain binding; no trusted environment-backed executable override. Image has no CGI/FPM executable. No workaround injected into executable caches/source, no PATH/request-controlled binary, no development server introduced.

Last detailed postflight: one retained reservation/item/OPEN gate, generations0/command results0/terminal receipts0; request198 still for_review. Not deleted, forced successful or falsely called rolled back. Pending reservation needs supported reconciliation after corrected broker deployment. Namespace and private broker authority state retained. **Supported `WORK_REQUEST_N03_EPOCH=0` contains close**: real authenticated retry422 before additional staging. Exact same image recreated under locked brief maintenance, private routing restored, health active. Do not repeatedly retry close, alter custody tables or enable epoch until broker validation.

Later order7241914814 already provides next implementation authority: smallest trusted absolute CLI executable selection and validation, fail closed; real Apache/subprocess reproduction/fix, affected hostile configuration/CLI/custody checks, narrowly independent delta+new artifact acceptance, same-stack replacement without DB installer/registry changes, supported reservation reconciliation, actual closure/egress/replay/denials; then normal protected exact-source/main integration. **None of that successor work has been performed by Codex yet.**

## 7. Map/Leaflet and Drive request — precisely not done

Owner asked to resolve Leaflet/maps, discover Talibon-released web maps and shared Drive data, and import suitable material on deployed host **after account cleanup**. We loaded Drive skill/tool discovery only; **no Drive search call, web search, file download, geometry/license assessment, Leaflet diagnosis, map source modification or real data import occurred**. Existing3 draft map fixtures are synthetic/provisional, not actual Talibon GIS releases. Do not claim official maps are installed or Leaflet fixed. First reproduce exact current map UI and source contract, identify whether accepted implementation uses Leaflet versus self-contained SVG, then evaluate authoritative source provenance, sensitivity, CRS/geometry/period/license and supported imports. No blind broad Drive ingestion.

## 8. How to take over safely

1. Read this checkpoint, linked authorities, current `DEPLOYED-EXECUTION-R1.md`, `OPERATIONS.md`, `RECOVERY.md`, current config and receipts. Historical `RELEASE.md` initial54-ledger instructions must not be replayed against current68-ledger registry.
2. Confirm sole active original owner and current browser session before account actions. All20 others already inactive at fresh readback; don't re-create QA users or reset Kirjane. Physical deletion remains unperformed and unsafe without supported lifecycle/dependency analysis.
3. Prioritize according to Engineer's direct current scope: account access removal is verified; map discovery has not started. Broker correction/main order remains outstanding, not cancelled, but no hidden successor is running. Coordinate one source writer; no concurrent untracked deployment by Codex after handoff.
4. Use strict known-host SSH and explicit Compose path. Read only scoped state; never print full `docker inspect Config.Env`, private env, APP_KEY, MFA, raw installer inputs or SQL credential diagnostics. Retain PGDATA/private storage/broker roots and unrelated volumes. Do not prune/reset/dump/snapshot/back up under current exception.
5. For future mutations acquire nonblocking maintenance lock, stop competing writers/health timer for declared window, serve503, validate only intended config/service, verify health/TLS/source, restore routing/monitor. Don't run old app on committed new schema. Keep private allowlist; no Siris activation without separate Engineer instruction.

Useful read-only commands (no secret values):
```sh
docker compose -p devtestportal -f /opt/devtestportal/infra/compose.yaml ps
systemctl status one-talibon-health.timer one-talibon-health.service
cat /var/lib/one-talibon/health.json
journalctl -u one-talibon-health.service --since '-30 minutes' --no-pager
ufw status verbose
ss -lntup
```

## 9. Remaining limitations / honesty of status

**DEPLOYED / host baseline healthy**; **NOT READY_FOR_SIRIS_QA**, **NOT MUNICIPAL_PRODUCTION_READY**. Main remains historicalf5a74a7b; conditional promotion authority is present but successful corrected release absent. Current evaluator accounts are suspended per latest owner instruction; earlier evaluator-ready credential claims are superseded. No broader UAT/Siris acceptance, full custody/egress/family-edition/delegation coverage, Leaflet fix or official GIS import claimed. Pending reboot, out-of-band recovery proof, external alerting and production recovery validation remain follow-ups. No backups/snapshots/dumps/reset, forced cascade/audit destruction, redundant deployed app, public rollout or main merge occurred.

This report uses fresh account/image/service/main readbacks plus retained execution evidence. Detailed ledger/security/custody counts were last checked by the earlier final operational postflight, not silently rerun as a new qualification at takeover. Mutations are stopped; Engineer can continue independently from the exact directories and records above.

# NX-CAL-03 Evidence-First Residual Closure (`NO_CODE_CHANGE` on Exact R3 `d1c3f466`)

- **Governing Directive:** https://github.com/Project-Intra-Smithy/engineering-hub/issues/203#issuecomment-7718253643
- **Jane Exact-SHA Approval (Preserved Untouched):** https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/92#pullrequestreview-6341896167
- **Nox Sole Residual Finding (`NX-CAL-03`):** https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/92#pullrequestreview-6341902002
- **Exact Unchanged R3 Candidate HEAD SHA:** `d1c3f466872741025fe9d09ad84120a7bbdd314a`
- **Exact Unchanged R3 Tree SHA:** `b8eb6aaa9d5dda0458c3ce4f1a8a4b69c3ea3c54`
- **Product Source Changes:** **`NO_CODE_CHANGE`** (Draft PR #92 HEAD untouched; Jane's exact-SHA `APPROVED` and all 15/15 hosted CI runs `49421711185`, `49421711236`, `49421713153` remain bound to `d1c3f466`).
- **Protected `main` (untouched):** `97b9bcdbabcc2a961211b6b140faf370667ef943`

## 1. Exhaustive Supported vs. Unsupported Eligibility-Loss Entry-Point Inventory

Audited all route files (`routes/web.php`, `routes/api.php`, `routes/console.php`), all controllers under `app/Http/Controllers/`, all console commands under `app/Console/Commands/`, and all Eloquent/query-builder writes across `app/`:

| Eligibility-Loss Operation | Status & Exact Entry Point | Enclosing Transaction Ownership |
| --- | --- | --- |
| **Account suspension** (`User.is_active = false`, `account_status = 'suspended'`) | **SUPPORTED & ROUTED:** `POST /admin/accounts/{user}/suspend` → `StaffActivationController::suspend` → `StaffActivationService::suspend` (`app/Services/StaffActivationService.php:179-194`) | **YES** — `$this->transaction(...)` (`DB::transaction(..., 3)` at line 386) locks `User`/`Employee`/`Department` via `lockContext()` before `$user->forceFill(...)->save()` (line 190). |
| **Account credential recovery** (`User.is_active = false`, `account_status = 'pending'`) | **SUPPORTED & ROUTED:** `POST /admin/accounts/{user}/recovery` → `StaffActivationController::recover` → `StaffActivationService::recover` (`app/Services/StaffActivationService.php:214-238`) | **YES** — `$this->transaction(...)` (`DB::transaction(..., 3)`) locks context before `$user->forceFill(...)->save()` (line 233). |
| **Employee transfer / office movement** (`Employee.department_id` changed) | **SUPPORTED SERVICE (archived HRIS, unrouted per `routes/web.php:242`):** `EmployeeLifecycleService::applyMovement` (`app/Services/EmployeeLifecycleService.php:310-457`) | **YES** — `DB::transaction(...)` (line 314) acquires `Employee::lockForUpdate()` (line 315) before `$lockedEmployee->update([...])` (line 369). |
| **Employee separation / offboarding** (`Employee.employment_status = 'separated'`, `separation_date` set, `User.is_active = false`) | **SUPPORTED SERVICE (archived HRIS, unrouted):** `EmployeeOffboardingService::finalize` (`app/Services/EmployeeOffboardingService.php:148-206`) | **YES** — `DB::transaction(...)` (line 152) locks `OffboardingCase` & `Employee` before `$employee->update([...])` (line 177) and `$employee->user->update(['is_active' => false])` (line 183). |
| **Onboarding link deactivation** (`User.is_active = false` if pre-existing active user) | **SUPPORTED SERVICE (archived HRIS, unrouted):** `EmployeeLifecycleService::completeOnboardingTask` (`app/Services/EmployeeLifecycleService.php:181-244`) | **YES** — `DB::transaction(...)` (line 183) encloses `$user->update(['is_active' => false])` (line 220) and `$employee->update(['user_id' => $user->id])` (line 223). |
| **Department deactivation** (`Department.is_active = false`) | **UNSUPPORTED:** Zero routed endpoints, controllers, services, or console commands mutate `Department.is_active` or delete `Department` rows (`DepartmentController` is strictly read-only). | N/A — defensive `Department::updated` observer retained in `CalendarAuthorityLifecycle` (revoking both `department_manager` and `municipality_publisher`). |
| **Employee unlinking** (`Employee.user_id = null` or reassignment) | **UNSUPPORTED:** Zero routed endpoints, controllers, services, or console commands unlink or reassign an existing `Employee.user_id` (`AdminEmployeeRegistrationController::store` creates with `user_id = null`; linking is one-way inside `DB::transaction`). | N/A — defensive `Employee::updated` `user_id` observer retained in `CalendarAuthorityLifecycle`. |
| **Employee / User deletion** (`Employee::delete()`, `User::delete()`) | **UNSUPPORTED:** Zero routed endpoints, controllers, services, or console commands delete `Employee` or `User` rows (also guarded by `restrictOnDelete` FKs). | N/A — defensive `Employee::deleted` observer retained in `CalendarAuthorityLifecycle`. |

## 2. Transaction-Boundary Assessment

Every actual supported eligibility-loss entry point in the application (both routed IAM routes and archived HRIS services) already owns an enclosing `DB::transaction(...)` **before** mutating `User` or `Employee` state. Inside each transaction:
1. Eloquent fires the post-update observer (`CalendarAuthorityLifecycle::revokeActiveForUser`), which executes inside a nested PostgreSQL `SAVEPOINT` via `DB::transaction(...)` (`CalendarAuthorityLifecycle::runFailClosed`), locks active `calendar_authorities` across both `department_manager` and `municipality_publisher` scopes, applies one-way terminal revocation (enforced at PG16 level by `calendar_authorities_terminal_revocation_trigger`), and records `calendar.authority.revoked` audit entries.
2. Any failure during invalidation or auditing propagates out of the observer and aborts the **enclosing** identity-transition transaction atomically—even when called with `DB::transactionLevel() === 0` (zero outer test transaction, zero `RefreshDatabase`).
3. No unsupported endpoint exists and no non-transactional supported write path was found. Therefore **`NO_CODE_CHANGE`** is required.

## 3. Isolated PostgreSQL 16 Verification Artifacts (`kirion_g1b_app`, PG 16.15)

- **6-Scenario Non-`RefreshDatabase` Entry-Point Proof (`DB::transactionLevel() === 0` before & after every scenario, `finalize.sql`-hardened `kirion_g1b_app`):**
  - Raw transcript: [`nx-cal-03-real-tx-transcript.txt`](nx-cal-03-real-tx-transcript.txt)
  - Structured receipt: [`nx-cal-03-real-tx-receipt.json`](nx-cal-03-real-tx-receipt.json)
  - Covers failure rollback + commit + post-restoration permanence across:
    1. `StaffActivationService::suspend` + `reactivate`
    2. `StaffActivationService::recover` + `redeem`
    3. `EmployeeLifecycleService::applyMovement` (transfer + return transfer)
    4. `EmployeeOffboardingService::finalize` (separation)
    5. Real Laravel HTTP Kernel `POST /admin/accounts/{user}/suspend` (500 atomic rollback + 302 commit)
    6. Real Laravel HTTP Kernel `POST /admin/accounts/{user}/recovery` (500 atomic rollback + 302 commit)
- **Raw Local PHPUnit `--testdox` Transcript under `finalize.sql`-Hardened `kirion_g1b_app` (`21/21` tests, `463` assertions):**
  - Raw transcript: [`calendar-phpunit-kirion_g1b_app-transcript.txt`](calendar-phpunit-kirion_g1b_app-transcript.txt)

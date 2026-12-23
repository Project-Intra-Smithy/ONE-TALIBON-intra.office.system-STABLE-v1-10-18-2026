"""Bound the deployment successor and prove the moved SQL policy is unchanged."""
from pathlib import Path
import json
import re
import subprocess
import sys

BASE = 'ad1d6d60e31e06a49c7eb15fdfbc192dc776179d'
PR83 = '51b9b948c8d0df6ab24513bdc80883de673f1199'
HOTFIX = '06a0ff154a163a8a8b9c91bc3d52171df92595d2'
MAIN_PR84 = 'd6fd1747084e46bdbbf249de7efd770c6a2d5805'
MAIN_PR85 = '5468c804aa5d710aba7e5ba1faa24d3f3b22872c'
MAIN_PR86 = 'a142289ff6a2a7ce7ee773baefe1f1b955b96061'
MAIN_PR89 = '4472bf980bac4504f7da1deabbca6086bf707ac0'
MAIN_PR90 = '5f42f9c01950271d9e12ae79e2aab048b9e470ea'
MAIN_PR91 = '97b9bcdbabcc2a961211b6b140faf370667ef943'
MAIN_PR92 = '7831482610126df0b60e146034feb8c8e0e78b2d'
MAIN_PR94 = '18f5a286a072b6fc298bd8f275198dbcf373e7e0'
MAIN_PR95 = 'e7cb30ca5e326dd2421291ce2e9d1b95aeaf5216'
MAIN_PR98 = '3596c720a41a45755daf29d55edb00ff95f92489'
MAIN_PR102 = '6029583459fa7e2e39dc454321e49b6d1b489683'
MAIN_PR100 = '5b43db63ba766f36c4fc6344daf00d5b82a55e61'
MAIN_PR99 = 'ae1e4a642c8e63726392c0652f37642fe1b65ebc'
MAIN_PR103 = '4cd0dde74c2c74d9da8feebe17ff977148046bbc'

PLANNING_MAPS_PATHS = frozenset({
    '.forge/memory/OT-PLANNING-MAPS-FIX-R1.md',
    'docs/planning/TALIBON-BASEMAP-PROVENANCE.md',
    'public/maps/talibon-basemap.geojson',
    'resources/css/base.css',
    'resources/js/components/maps/InteractiveReferenceMap.tsx',
    'scripts/ci/verify-persistent-successor.py',
    'tests/Frontend/m4-planning-suite-contract.test.mjs',
})

PARITY_PATHS = frozenset({
    'docs/planning/TALIBON-BASEMAP-PROVENANCE.md',
    'public/maps/talibon-basemap.geojson',
    'public/maps/talibon-clup-zoning.jpg',
    'public/maps/talibon-hazard-drrm.jpg',
    'public/maps/talibon-ppdo-base.jpg',
    'resources/js/components/maps/InteractiveReferenceMap.tsx',
    'resources/js/data/talibonReferenceCatalog.ts',
    'resources/js/pages/PlanningMaps/Index.tsx',
    'scripts/ci/verify-persistent-successor.py',
    'tests/Frontend/m4-planning-suite-contract.test.mjs',
})

PILOT_READINESS_PATHS = frozenset({
    'app/Console/Commands/SendWorkRequestDueRemindersCommand.php',
    'app/Http/Controllers/AuditController.php',
    'app/Http/Middleware/SecurityHeaders.php',
    'bootstrap/app.php',
    'composer.lock',
    'config/workflow.php',
    'public/brand/municipal.logo.png',
    'resources/js/components/maps/InteractiveReferenceMap.tsx',
    'resources/js/components/dashboard/SystemOverview.tsx',
    'resources/js/components/maps/MapExplorerControls.tsx',
    'resources/js/components/maps/MapGalleryCard.tsx',
    'resources/js/components/maps/MapPlateDialog.tsx',
    'resources/js/components/maps/MapStudioView.tsx',
    'resources/js/layouts/AppLayout.tsx',
    'resources/js/lib/backgroundSync.ts',
    'resources/js/pages/Admin/Index.tsx',
    'resources/js/pages/Dashboard.tsx',
    'resources/js/pages/Departments/Index.tsx',
    'resources/js/pages/PlanningMaps/Index.tsx',
    'routes/console.php',
    'scripts/ci/verify-persistent-successor.py',
    'tests/Feature/SecurityHeadersCspTest.php',
    'tests/Feature/WorkRequestOverdueAndReminderTest.php',
    'tests/Frontend/background-sync-coalescing.test.mjs',
    'tests/Frontend/m4-planning-suite-contract.test.mjs',
    'tests/Frontend/office-directory-status.test.mjs',
})

OPERATIONAL_UX_PATHS = frozenset({
    'app/Console/Commands/SendWorkRequestDueRemindersCommand.php',
    'app/Domain/Workflow/Authorization/TransactionAccessDecider.php',
    'app/Domain/Workflow/Listeners/NotifyWorkflowTransactionMutation.php',
    'app/Domain/Workflow/WorkflowDefinitionResolver.php',
    'app/Http/Controllers/TransactionLiveController.php',
    'app/Http/Requests/TransitionWorkRequestRequest.php',
    'app/Policies/TransactionPolicy.php',
    'app/Services/TransactionEvidenceService.php',
    'app/Services/TransactionLiveQuery.php',
    'app/Services/TransactionWorkflowService.php',
    'config/workflow.php',
    'resources/js/components/shell/CommandPalette.tsx',
    'resources/js/components/shell/PortalTools.tsx',
    'resources/js/components/ui/StatusBadge.tsx',
    'resources/js/layouts/AppLayout.tsx',
    'resources/js/lib/format.ts',
    'resources/js/pages/Dashboard.tsx',
    'resources/js/pages/PlanningMaps/Index.tsx',
    'resources/js/pages/Reports/Index.tsx',
    'resources/js/pages/Transactions/Index.tsx',
    'resources/js/pages/Transactions/Show.tsx',
    'routes/web.php',
    'scripts/ci/verify-persistent-successor.py',
    'tests/Feature/WorkRequestOverdueAndReminderTest.php',
    'tests/Feature/WorkRequests/WorkRequestOperationalUxNotificationTest.php',
    'tests/Feature/WorkRequests/WorkRequestOriginAcceptanceD01Test.php',
    'tests/Frontend/work-request-live-evidence-and-shell-ux.test.mjs',
})

CALENDAR_START_SYNC_PATHS = frozenset({
    '.forge/memory/WORK-PACKAGE-REGISTER.md',
    'scripts/ci/verify-persistent-successor.py',
})

AUTHORIZED_ADDITIVE_MIGRATIONS = frozenset({
    'database/migrations/2026_12_15_000001_create_calendar_authorities_table.php',
    'database/migrations/2026_12_15_010001_add_work_request_assignment_and_validation_fields.php',
    'database/migrations/2026_12_15_020001_create_institutional_dms_tables.php',
    'database/migrations/2026_12_19_000001_simplify_operational_delegations_and_work_request_closure.php',
    'database/migrations/2026_12_23_000001_add_drras_transaction_standardization.php',
})

CALENDAR_MANAGEMENT_PATHS = frozenset({
    'app/Deployment/PersistentInstaller.php',
    'app/Deployment/PersistentSecurity.php',
    'app/Deployment/SecurityCatalog.php',
    'app/Http/Controllers/AdminDashboardController.php',
    'app/Http/Controllers/CalendarAuthorityController.php',
    'app/Http/Controllers/CalendarController.php',
    'app/Http/Controllers/CalendarManualEventController.php',
    'app/Models/CalendarAuthority.php',
    'app/Models/CalendarEvent.php',
    'app/Providers/AppServiceProvider.php',
    'app/Services/CalendarAuthorityLifecycle.php',
    'app/Services/CalendarManualEventAccess.php',
    'app/Services/CalendarWorkspaceQueryService.php',
    'config/calendar.php',
    'database/deployment/finalize.sql',
    'database/deployment/security-contract.json',
    'database/migrations/2026_12_15_000001_create_calendar_authorities_table.php',
    'resources/js/components/calendar/CalendarAuthorityDialog.tsx',
    'resources/js/components/calendar/CalendarEventDetails.tsx',
    'resources/js/components/calendar/CalendarManualEventDialog.tsx',
    'resources/js/components/calendar/CalendarMonthView.tsx',
    'resources/js/pages/Admin/Index.tsx',
    'resources/js/pages/Calendar/Index.tsx',
    'routes/web.php',
    'scripts/ci/verify-persistent-successor.py',
    'tests/Feature/CalendarManualEventCrudTest.php',
    'tests/Feature/LegacyCustodyFoundationTest.php',
    'tests/Frontend/calendar-manual-management.test.mjs',
})

CALENDAR_CLOSE_SYNC_PATHS = frozenset({
    '.forge/memory/WORK-PACKAGE-REGISTER.md',
    'scripts/ci/verify-persistent-successor.py',
})

DUAL_START_SYNC_PATHS = frozenset({
    '.forge/memory/WORK-PACKAGE-REGISTER.md',
})

OFFICE_ENROLLMENT_PATHS = frozenset({
    'app/Console/Commands/EnrollDirectoryOffices.php',
    'app/Services/DirectoryOfficeEnrollment.php',
    'config/office_directory.php',
    'database/seeders/MunicipalityStructureSeeder.php',
    'tests/Feature/OfficeDirectoryCatalogTest.php',
    'tests/Feature/Phase1OrganizationRoutingTest.php',
    'tests/office-directory-emergency-ui.test.mjs',
})

MAYOR_LIFECYCLE_PATHS = frozenset({
    '.forge/memory/WORK-PACKAGE-REGISTER.md',
    'app/Console/Commands/ManageMayorAccountCommand.php',
    'app/Services/StaffActivationService.php',
    'resources/js/pages/Admin/Index.tsx',
    'scripts/ci/verify-persistent-successor.py',
    'tests/Feature/MayorAccountLifecycleTest.php',
})

WORK_REQUESTS_CYCLE2_PATHS = frozenset({
    'app/Console/Commands/ReconcileWorkRequestCalendarProjectionsCommand.php',
    'app/Deployment/PersistentInstaller.php',
    'app/Deployment/SecurityCatalog.php',
    'app/Domain/Authorization/AuthorizationContext.php',
    'app/Domain/Workflow/Authorization/TransactionAccessDecider.php',
    'app/Domain/Workflow/Authorization/TransactionActorEligibility.php',
    'app/Domain/Workflow/Authorization/TransactionAuthorizationContextFactory.php',
    'app/Domain/Workflow/Authorization/WorkRequestRecipientEligibility.php',
    'app/Domain/Workflow/Listeners/NotifyWorkflowTransactionMutation.php',
    'app/Domain/Workflow/WorkflowDefinitionResolver.php',
    'app/Http/Controllers/TransactionController.php',
    'app/Http/Controllers/WorkRequestValidationDelegateController.php',
    'app/Http/Requests/StoreWorkRequestRequest.php',
    'app/Http/Requests/TransitionWorkRequestRequest.php',
    'app/Models/WorkRequestValidationDelegate.php',
    'app/Models/WorkflowTransaction.php',
    'app/Policies/TransactionPolicy.php',
    'app/Providers/AppServiceProvider.php',
    'app/Services/TransactionEvidenceService.php',
    'app/Services/TransactionLiveQuery.php',
    'app/Services/TransactionWorkflowService.php',
    'app/Services/WorkQueueItemPresenter.php',
    'app/Services/WorkQueueQuery.php',
    'app/Services/WorkRequestCalendarProjectionReconciler.php',
    'app/Services/WorkRequestCreationOptions.php',
    'app/Services/WorkRequestValidationDelegateLifecycle.php',
    'app/Services/WorkRequestValidationDelegateService.php',
    'config/workflow.php',
    'database/deployment/finalize.sql',
    'database/deployment/security-contract.json',
    'database/migrations/2026_12_15_010001_add_work_request_assignment_and_validation_fields.php',
    'resources/js/components/work-queue/ValidationDelegatesDialog.tsx',
    'resources/js/components/work-queue/types.ts',
    'resources/js/lib/format.ts',
    'resources/js/pages/Transactions/Create.tsx',
    'resources/js/pages/Transactions/Index.tsx',
    'resources/js/pages/Transactions/Show.tsx',
    'routes/console.php',
    'routes/web.php',
    'scripts/ci/verify-persistent-successor.py',
    'tests/Feature/LegacyCustodyFoundationTest.php',
    'tests/Feature/WorkRequests/WorkRequestCreationOptionsTest.php',
    'tests/Feature/WorkRequests/WorkRequestDirectAssignmentAndValidationTest.php',
    'tests/Frontend/work-request-direct-assignment-and-validation.test.mjs',
})

INSTITUTIONAL_DMS_PATHS = frozenset({
    'app/Deployment/PersistentInstaller.php',
    'app/Deployment/PersistentSecurity.php',
    'app/Deployment/SecurityCatalog.php',
    'app/Http/Controllers/DocumentCenterController.php',
    'app/Http/Controllers/InstitutionalDmsController.php',
    'app/Http/Requests/RecordsIndexRequest.php',
    'app/Models/DmsCollection.php',
    'app/Models/DmsCustodian.php',
    'app/Models/DmsDocument.php',
    'app/Models/DmsDocumentVersion.php',
    'app/Models/DmsFolder.php',
    'app/Models/DmsStorageOperation.php',
    'app/Providers/AppServiceProvider.php',
    'app/Services/InstitutionalDms/InstitutionalDmsAccess.php',
    'app/Services/InstitutionalDms/InstitutionalDmsCustodianLifecycle.php',
    'app/Services/InstitutionalDms/InstitutionalDmsService.php',
    'app/Services/InstitutionalDms/InstitutionalDmsStorageService.php',
    'app/Services/InstitutionalDms/InstitutionalDmsWorkspaceQuery.php',
    'config/filesystems.php',
    'config/institutional_dms.php',
    'database/deployment/finalize.sql',
    'database/deployment/security-contract.json',
    'database/migrations/2026_12_15_020001_create_institutional_dms_tables.php',
    'resources/js/components/documents/ManagedFilesWorkspace.tsx',
    'resources/js/components/documents/managedFilesTypes.ts',
    'resources/js/pages/Documents/Index.tsx',
    'routes/web.php',
    'scripts/ci/verify-persistent-successor.py',
    'tests/Feature/InstitutionalDmsTest.php',
    'tests/Feature/LegacyCustodyFoundationTest.php',
    'tests/Frontend/institutional-dms-workspace.test.mjs',
})

DMS_EVIDENCE_PATH_RE = re.compile(r'^\.forge/evidence/ot-post-uat0-dms-r1/[A-Za-z0-9._/-]+$')

OPERATIONAL_UX_SIMPLIFICATION_PATHS = frozenset({
    'app/Deployment/PersistentInstaller.php',
    'app/Deployment/SecurityCatalog.php',
    'app/Domain/Authorization/AuthorizationContext.php',
    'app/Domain/Workflow/Authorization/TransactionAccessDecider.php',
    'app/Domain/Workflow/Authorization/TransactionAuthorizationContextFactory.php',
    'app/Domain/Workflow/WorkflowDefinitionResolver.php',
    'app/Http/Controllers/CalendarAuthorityController.php',
    'app/Http/Controllers/CalendarController.php',
    'app/Http/Controllers/InstitutionalDmsController.php',
    'app/Http/Controllers/TransactionController.php',
    'app/Http/Requests/RecordsIndexRequest.php',
    'app/Http/Requests/TransitionWorkRequestRequest.php',
    'app/Policies/TransactionPolicy.php',
    'app/Services/CalendarManualEventAccess.php',
    'app/Services/CalendarService.php',
    'app/Services/InstitutionalDms/InstitutionalDmsAccess.php',
    'app/Services/InstitutionalDms/InstitutionalDmsService.php',
    'app/Services/InstitutionalDms/InstitutionalDmsStorageService.php',
    'app/Services/InstitutionalDms/InstitutionalDmsWorkspaceQuery.php',
    'app/Services/Reports/TransactionOperationalReportQuery.php',
    'app/Services/TransactionLiveQuery.php',
    'app/Services/TransactionWorkflowService.php',
    'app/Services/WorkRequestCalendarProjectionReconciler.php',
    'app/Services/WorkRequestCreationOptions.php',
    'config/workflow.php',
    'database/deployment/security-contract.json',
    'database/migrations/2026_12_19_000001_simplify_operational_delegations_and_work_request_closure.php',
    'resources/js/components/calendar/CalendarAuthorityDialog.tsx',
    'resources/js/components/calendar/CalendarManualEventDialog.tsx',
    'resources/js/components/calendar/CalendarMonthView.tsx',
    'resources/js/components/documents/ManagedFilesWorkspace.tsx',
    'resources/js/components/documents/managedFilesTypes.ts',
    'resources/js/components/ui/PageHeader.tsx',
    'resources/js/components/ui/StatusBadge.tsx',
    'resources/js/lib/format.ts',
    'resources/js/pages/Admin/Index.tsx',
    'resources/js/pages/Calendar/Index.tsx',
    'resources/js/pages/Documents/Index.tsx',
    'resources/js/pages/Transactions/Create.tsx',
    'resources/js/pages/Transactions/Index.tsx',
    'resources/js/pages/Transactions/Show.tsx',
    'routes/web.php',
    'scripts/ci/verify-persistent-successor.py',
    'tests/Feature/CalendarManualEventCrudTest.php',
    'tests/Feature/CommonWork/UnifiedMyWorkQueryExtendedTest.php',
    'tests/Feature/InstitutionalDmsTest.php',
    'tests/Feature/LegacyCustodyFoundationTest.php',
    'tests/Feature/OperationalUxSimplificationTest.php',
    'tests/Feature/WorkRequests/OrdinaryWorkRequestClosureTest.php',
    'tests/Feature/WorkRequests/WorkRequestOperationalUxNotificationTest.php',
    'tests/Feature/WorkflowDefinitionNormalizationTest.php',
    'tests/Frontend/calendar-manual-management.test.mjs',
    'tests/Frontend/institutional-dms-workspace.test.mjs',
    'tests/Frontend/operational-ux-simplification.test.mjs',
})

UX_SIMPLIFICATION_EVIDENCE_PATH_RE = re.compile(r'^\.forge/evidence/ot-operational-ux-simplification-r1/[A-Za-z0-9._/-]+$')

DRRAS_CYCLE4_PATHS = frozenset({
    'app/Deployment/PersistentInstaller.php',
    'app/Deployment/SecurityCatalog.php',
    'app/Domain/Workflow/Authorization/TransactionAccessDecider.php',
    'app/Domain/Workflow/Authorization/TransactionAuthorizationContextFactory.php',
    'app/Domain/Workflow/WorkflowDefinitionResolver.php',
    'app/Http/Controllers/TransactionController.php',
    'app/Http/Controllers/TransactionLiveController.php',
    'app/Http/Controllers/TransactionReviewEntryController.php',
    'app/Http/Requests/StoreTransactionReviewEntryRequest.php',
    'app/Http/Requests/StoreWorkRequestRequest.php',
    'app/Http/Requests/TransitionWorkRequestRequest.php',
    'app/Models/TransactionReviewEntry.php',
    'app/Models/WorkflowTransaction.php',
    'app/Policies/TransactionPolicy.php',
    'app/Services/CorrespondenceRoutingService.php',
    'app/Services/Reports/ReportValuePresenter.php',
    'app/Services/Reports/TransactionOperationalReportQuery.php',
    'app/Services/TransactionLiveQuery.php',
    'app/Services/TransactionReviewEntryService.php',
    'app/Services/TransactionSlipPresenter.php',
    'app/Services/TransactionWorkflowService.php',
    'app/Services/WorkQueueItemPresenter.php',
    'app/Services/WorkQueueQuery.php',
    'app/Services/WorkRequestCreationOptions.php',
    'config/work_requests.php',
    'config/workflow.php',
    'database/deployment/finalize.sql',
    'database/deployment/security-contract.json',
    'database/migrations/2026_12_23_000001_add_drras_transaction_standardization.php',
    'resources/css/print.css',
    'resources/js/components/correspondence/CorrespondenceActionPanel.tsx',
    'resources/js/components/transactions/DrrasSlipPrintView.tsx',
    'resources/js/components/transactions/DrrasWorkspaceSections.tsx',
    'resources/js/components/transactions/drrasTypes.ts',
    'resources/js/components/ui/StatusBadge.tsx',
    'resources/js/components/work-queue/WorkItemList.tsx',
    'resources/js/components/work-queue/types.ts',
    'resources/js/lib/format.ts',
    'resources/js/pages/Reports/Index.tsx',
    'resources/js/pages/Transactions/Create.tsx',
    'resources/js/pages/Transactions/Index.tsx',
    'resources/js/pages/Transactions/Show.tsx',
    'routes/web.php',
    'scripts/ci/verify-persistent-successor.py',
    'tests/Feature/CorePortalReportsTest.php',
    'tests/Feature/LegacyCustodyFoundationTest.php',
    'tests/Feature/WorkRequests/TransactionDrrasStandardizationTest.php',
    'tests/Feature/WorkflowDefinitionNormalizationTest.php',
    'tests/Frontend/drras-transaction-standardization.test.mjs',
    'tests/Frontend/work-request-return-context.test.mjs',
})

DRRAS_CYCLE4_EVIDENCE_PATH_RE = re.compile(r'^\.forge/evidence/ot-drras-cycle4-r1/[A-Za-z0-9._/-]+$')

SECURITY_CONTRACT_SHARD_RE = re.compile(r'^database/deployment/security-contract/[a-z_]+-\d+\.json$')


def git(*args):
    return subprocess.check_output(['git', *args])


def assert_post_pr84_bounded(paths: set[str]) -> None:
    unexpected = paths - PLANNING_MAPS_PATHS
    assert not unexpected, unexpected


def assert_post_pr85_bounded(paths: set[str]) -> None:
    unexpected = paths - PARITY_PATHS
    assert not unexpected, unexpected


def assert_post_pr86_bounded(paths: set[str]) -> None:
    unexpected = paths - PILOT_READINESS_PATHS
    assert not unexpected, unexpected


def assert_post_pr89_bounded(paths: set[str]) -> None:
    unexpected = paths - OPERATIONAL_UX_PATHS
    assert not unexpected, unexpected


def assert_post_pr90_bounded(paths: set[str]) -> None:
    unexpected = paths - CALENDAR_START_SYNC_PATHS
    assert not unexpected, unexpected


def assert_post_pr91_bounded(paths: set[str]) -> None:
    unexpected = {
        p for p in paths
        if p not in CALENDAR_MANAGEMENT_PATHS and not SECURITY_CONTRACT_SHARD_RE.match(p)
    }
    assert not unexpected, unexpected


def assert_post_pr92_bounded(paths: set[str]) -> None:
    unexpected = paths - CALENDAR_CLOSE_SYNC_PATHS - OFFICE_ENROLLMENT_PATHS - {'composer.lock'}
    assert not unexpected, unexpected
    office_paths = paths & OFFICE_ENROLLMENT_PATHS
    assert not office_paths or office_paths == OFFICE_ENROLLMENT_PATHS, 'Incomplete office enrollment change set'


def assert_post_pr98_bounded(paths: set[str]) -> None:
    unexpected = paths - MAYOR_LIFECYCLE_PATHS
    assert not unexpected, unexpected


def assert_post_pr94_bounded(paths: set[str]) -> None:
    unexpected = paths - DUAL_START_SYNC_PATHS
    assert not unexpected, unexpected


def assert_post_pr102_bounded(paths: set[str]) -> None:
    unexpected = {
        p for p in paths
        if p not in WORK_REQUESTS_CYCLE2_PATHS and not SECURITY_CONTRACT_SHARD_RE.match(p)
    }
    assert not unexpected, unexpected


def assert_post_pr100_bounded(paths: set[str]) -> None:
    unexpected = {
        p for p in paths
        if p not in INSTITUTIONAL_DMS_PATHS
        and p != 'composer.lock'
        and not SECURITY_CONTRACT_SHARD_RE.match(p)
        and not DMS_EVIDENCE_PATH_RE.match(p)
    }
    assert not unexpected, unexpected


def assert_post_pr99_bounded(paths: set[str]) -> None:
    unexpected = {
        p for p in paths
        if p not in OPERATIONAL_UX_SIMPLIFICATION_PATHS
        and not SECURITY_CONTRACT_SHARD_RE.match(p)
        and not UX_SIMPLIFICATION_EVIDENCE_PATH_RE.match(p)
    }
    assert not unexpected, unexpected


def assert_post_pr103_bounded(paths: set[str]) -> None:
    unexpected = {
        p for p in paths
        if p not in DRRAS_CYCLE4_PATHS
        and p != 'composer.lock'
        and not SECURITY_CONTRACT_SHARD_RE.match(p)
        and not DRRAS_CYCLE4_EVIDENCE_PATH_RE.match(p)
    }
    assert not unexpected, unexpected


def run_self_test() -> None:
    assert_post_pr84_bounded(set(PLANNING_MAPS_PATHS))
    assert_post_pr85_bounded(set(PARITY_PATHS))
    assert_post_pr86_bounded(set(PILOT_READINESS_PATHS))
    assert_post_pr89_bounded(set(OPERATIONAL_UX_PATHS))
    assert_post_pr90_bounded(set(CALENDAR_START_SYNC_PATHS))
    assert_post_pr91_bounded(set(CALENDAR_MANAGEMENT_PATHS) | {'database/deployment/security-contract/columns-4.json'})
    assert_post_pr92_bounded(set(CALENDAR_CLOSE_SYNC_PATHS))
    assert_post_pr92_bounded(set(CALENDAR_CLOSE_SYNC_PATHS) | set(OFFICE_ENROLLMENT_PATHS))
    assert_post_pr92_bounded(set(CALENDAR_CLOSE_SYNC_PATHS) | set(OFFICE_ENROLLMENT_PATHS) | {'composer.lock'})
    assert_post_pr98_bounded(set(MAYOR_LIFECYCLE_PATHS))
    assert_post_pr94_bounded(set(DUAL_START_SYNC_PATHS))
    assert_post_pr102_bounded(set(WORK_REQUESTS_CYCLE2_PATHS) | {'database/deployment/security-contract/columns-4.json'})
    assert_post_pr100_bounded(
        set(INSTITUTIONAL_DMS_PATHS)
        | {'database/deployment/security-contract/columns-19.json', '.forge/evidence/ot-post-uat0-dms-r1/README.md'}
    )
    assert_post_pr100_bounded(
        set(INSTITUTIONAL_DMS_PATHS)
        | {'composer.lock', 'database/deployment/security-contract/columns-19.json', '.forge/evidence/ot-post-uat0-dms-r1/README.md'}
    )
    assert_post_pr99_bounded(
        set(OPERATIONAL_UX_SIMPLIFICATION_PATHS)
        | {'database/deployment/security-contract/constraints-1.json', '.forge/evidence/ot-operational-ux-simplification-r1/README.md'}
    )
    assert_post_pr103_bounded(
        set(DRRAS_CYCLE4_PATHS)
        | {'composer.lock', 'database/deployment/security-contract/columns-21.json', '.forge/evidence/ot-drras-cycle4-r1/README.md'}
    )
    try:
        assert_post_pr92_bounded(set(CALENDAR_CLOSE_SYNC_PATHS) | {'config/office_directory.php'})
    except AssertionError:
        pass
    else:
        raise SystemExit('Self-test failed: partial office enrollment change set accepted')
    for rejected in ({'.forge/memory/WORK-PACKAGE-REGISTER.md'},):
        try:
            assert_post_pr91_bounded(set(CALENDAR_MANAGEMENT_PATHS) | rejected)
        except AssertionError:
            continue
        raise SystemExit('Self-test failed: pre-PR92 verifier accepted premature CLOSE metadata')
    for rejected in (
        {'app/Http/Controllers/CalendarController.php'},
        {'app/Http/Controllers/DocumentCenterController.php'},
        {'app/Services/Custody/WorkRequestN03CloseService.php'},
        {'database/migrations/2026_12_15_000001_create_calendar_authorities_table.php'},
        {'database/migrations/2026_12_15_020001_create_institutional_dms_tables.php'},
        {'database/deployment/g2b.sql'},
        {'.forge/memory/WORK-PACKAGE-REGISTER.md'},
    ):
        try:
            assert_post_pr102_bounded(set(WORK_REQUESTS_CYCLE2_PATHS) | rejected)
        except AssertionError:
            continue
        raise SystemExit(f'Self-test failed: post-PR102 verifier did not reject {rejected}')
    for rejected in (
        {'app/Http/Controllers/CalendarController.php'},
        {'app/Http/Controllers/TransactionController.php'},
        {'app/Services/Custody/WorkRequestN03CloseService.php'},
        {'database/migrations/2026_12_15_010001_add_work_request_assignment_and_validation_fields.php'},
        {'database/deployment/g2b.sql'},
        {'.forge/memory/WORK-PACKAGE-REGISTER.md'},
    ):
        try:
            assert_post_pr100_bounded(set(INSTITUTIONAL_DMS_PATHS) | rejected)
        except AssertionError:
            continue
        raise SystemExit(f'Self-test failed: post-PR100 verifier did not reject {rejected}')
    for rejected in ({'app/Http/Controllers/CalendarController.php'}, {'database/deployment/security-contract/columns-4.json'}, {'database/deployment/finalize.sql'}):
        try:
            assert_post_pr92_bounded(set(CALENDAR_CLOSE_SYNC_PATHS) | rejected)
        except AssertionError:
            continue
        raise SystemExit(f'Self-test failed: post-PR92 verifier did not reject {rejected}')
    try:
        assert_post_pr90_bounded(set(CALENDAR_START_SYNC_PATHS) | {'app/Http/Controllers/CalendarController.php'})
        raise SystemExit('Self-test failed: post-PR90 verifier did not reject CalendarController.php')
    except AssertionError:
        pass
    for rejected in (
        {'app/Services/Custody/WorkRequestN03CloseService.php'},
        {'database/deployment/finalize.sql'},
        {'database/deployment/g2b.sql'},
        {'database/migrations/2026_12_15_000001_create_calendar_authorities_table.php'},
        {'database/migrations/2026_12_15_020001_create_institutional_dms_tables.php'},
    ):
        try:
            assert_post_pr99_bounded(set(OPERATIONAL_UX_SIMPLIFICATION_PATHS) | rejected)
        except AssertionError:
            continue
        raise SystemExit(f'Self-test failed: post-PR99 verifier did not reject {rejected}')
    for rejected in (
        {'app/Services/Custody/WorkRequestN03CloseService.php'},
        {'app/Http/Controllers/CalendarController.php'},
        {'app/Http/Controllers/DocumentCenterController.php'},
        {'database/deployment/g2b.sql'},
        {'database/migrations/2026_12_19_000001_simplify_operational_delegations_and_work_request_closure.php'},
        {'.forge/memory/WORK-PACKAGE-REGISTER.md'},
    ):
        try:
            assert_post_pr103_bounded(set(DRRAS_CYCLE4_PATHS) | rejected)
        except AssertionError:
            continue
        raise SystemExit(f'Self-test failed: post-PR103 verifier did not reject {rejected}')
    for rejected in (
        {'app/Models/User.php'},
        {'.forge/memory/UNRELATED-MISSION.md'},
        {'database/migrations/2026_11_19_200000_create_legacy_custody_foundation.php'},
        {'database/deployment/g1b.sql'},
        {'database/deployment/security-contract/evil.php'},
        {'.github/workflows/functional-completion-pg16.yml'},
        {'composer.json'},
        {'public/maps/ppdo-bohol-talibon-base-map.jpg'},
        {'app/Services/OfficeDirectoryCatalog.php'},
    ):
        for check, base_set in (
            (assert_post_pr84_bounded, PLANNING_MAPS_PATHS),
            (assert_post_pr85_bounded, PARITY_PATHS),
            (assert_post_pr86_bounded, PILOT_READINESS_PATHS),
            (assert_post_pr89_bounded, OPERATIONAL_UX_PATHS),
            (assert_post_pr90_bounded, CALENDAR_START_SYNC_PATHS),
            (assert_post_pr91_bounded, CALENDAR_MANAGEMENT_PATHS),
            (assert_post_pr92_bounded, CALENDAR_CLOSE_SYNC_PATHS | OFFICE_ENROLLMENT_PATHS),
            (assert_post_pr94_bounded, DUAL_START_SYNC_PATHS),
            (assert_post_pr98_bounded, MAYOR_LIFECYCLE_PATHS),
            (assert_post_pr102_bounded, WORK_REQUESTS_CYCLE2_PATHS),
            (assert_post_pr100_bounded, INSTITUTIONAL_DMS_PATHS),
            (assert_post_pr99_bounded, OPERATIONAL_UX_SIMPLIFICATION_PATHS),
            (assert_post_pr103_bounded, DRRAS_CYCLE4_PATHS),
        ):
            try:
                check(set(base_set) | rejected)
            except AssertionError:
                continue
            raise SystemExit(f'Self-test failed: verifier did not reject {rejected}')
    print('Persistent successor self-test: negative path rejection PASS')


if '--self-test' in sys.argv[1:]:
    run_self_test()
    raise SystemExit(0)


# Anchor exact accepted lineage: BASE -> PR83 -> HOTFIX -> MAIN_PR84 -> MAIN_PR85 -> MAIN_PR86 -> MAIN_PR89 -> MAIN_PR90 -> MAIN_PR91 -> MAIN_PR92 -> MAIN_PR94 -> MAIN_PR95 -> MAIN_PR98 -> MAIN_PR102 -> MAIN_PR100 -> MAIN_PR99 -> MAIN_PR103 -> DRRAS Cycle 4
for ancestor in (BASE, PR83, HOTFIX, MAIN_PR84, MAIN_PR85, MAIN_PR86, MAIN_PR89, MAIN_PR90, MAIN_PR91, MAIN_PR92, MAIN_PR94, MAIN_PR95, MAIN_PR98, MAIN_PR102, MAIN_PR100, MAIN_PR99, MAIN_PR103):
    subprocess.run(['git', 'merge-base', '--is-ancestor', ancestor, 'HEAD'], check=True)

hotfix_paths = {
    'app/Services/Custody/Broker/ProcessStorageBrokerClient.php',
    'config/legacy_custody.php',
    'tests/Feature/LegacyCustodyK3BrokerIsolationTest.php',
}
assert set(git('diff', '--name-only', PR83, HOTFIX).decode().splitlines()) == hotfix_paths

ci_successor_paths = {
    'scripts/ci/verify-persistent-successor.py',
    '.github/workflows/functional-completion-pg16.yml',
    '.github/workflows/tcds-phase-a-presentation.yml',
}
assert set(git('diff', '--name-only', HOTFIX, MAIN_PR84).decode().splitlines()) == ci_successor_paths

pr85_changed = set(git('diff', '--name-only', MAIN_PR84, MAIN_PR85).decode().splitlines())
assert_post_pr84_bounded(pr85_changed)

pr86_changed = set(git('diff', '--name-only', MAIN_PR85, MAIN_PR86).decode().splitlines())
assert_post_pr85_bounded(pr86_changed)

pr89_changed = set(git('diff', '--name-only', MAIN_PR86, MAIN_PR89).decode().splitlines())
assert_post_pr86_bounded(pr89_changed)

pr90_changed = set(git('diff', '--name-only', MAIN_PR89, MAIN_PR90).decode().splitlines())
assert_post_pr89_bounded(pr90_changed)

pr91_changed = set(git('diff', '--name-only', MAIN_PR90, MAIN_PR91).decode().splitlines())
assert_post_pr90_bounded(pr91_changed)

pr92_changed = set(git('diff', '--name-only', MAIN_PR91, MAIN_PR92).decode().splitlines())
assert_post_pr91_bounded(pr92_changed)

pr94_changed = set(git('diff', '--name-only', MAIN_PR92, MAIN_PR94).decode().splitlines())
assert_post_pr92_bounded(pr94_changed)

pr95_changed = set(git('diff', '--name-only', MAIN_PR94, MAIN_PR95).decode().splitlines())
assert_post_pr94_bounded(pr95_changed)

pr98_changed = set(git('diff', '--name-only', MAIN_PR95, MAIN_PR98).decode().splitlines())
assert_post_pr92_bounded(pr98_changed)

pr102_changed = set(git('diff', '--name-only', MAIN_PR98, MAIN_PR102).decode().splitlines())
assert_post_pr98_bounded(pr102_changed)

pr100_changed = set(git('diff', '--name-only', MAIN_PR102, MAIN_PR100).decode().splitlines())
assert_post_pr102_bounded(pr100_changed)

pr99_changed = set(git('diff', '--name-only', MAIN_PR100, MAIN_PR99).decode().splitlines())
assert_post_pr100_bounded(pr99_changed)

pr103_changed = set(git('diff', '--name-only', MAIN_PR99, MAIN_PR103).decode().splitlines())
assert_post_pr99_bounded(pr103_changed)

post_pr103_changed = set(git('diff', '--name-only', MAIN_PR103, 'HEAD').decode().splitlines())
assert_post_pr103_bounded(post_pr103_changed)


allowed = {
    'app/Deployment/PersistentInstaller.php', 'app/Console/Commands/InstallPersistent.php',
    'scripts/ci/verify-persistent-successor.py', 'tests/Manual/persistent-install-rehearsal.py',
    '.github/workflows/functional-completion-pg16.yml', '.github/workflows/persistent-install-pg16.yml',
    'docs/deployment/PERSISTENT-PG16.md', 'docs/deployment/PG16-SUPPORTED-BOUNDARY.md',
    'app/Deployment/SupportedPg16.php', 'app/Deployment/SecurityCatalog.php', 'app/Deployment/PersistentSecurity.php', 'app/Deployment/CredentialBoundary.php',
    'scripts/deployment/verified-install.py', 'scripts/deployment/build-package.py',
    'tests/Manual/build-security-contract.php', 'config/database.php',
}
changed = set(git('diff', '--name-only', BASE, 'HEAD').decode().splitlines())
guarded = set()
base_migrations = set(git('ls-tree', '-r', '--name-only', BASE, 'database/migrations').decode().splitlines())
for p in Path('database/migrations').glob('*.php'):
    posix_path = p.as_posix()
    if posix_path in AUTHORIZED_ADDITIVE_MIGRATIONS:
        assert posix_path not in base_migrations, f'Authorized additive migration already existed at BASE: {posix_path}'
        continue
    old = git('show', BASE+':'+posix_path).decode()
    current = p.read_text(encoding='utf-8')
    if 'N03_DISPOSABLE_LEASE' in old:
        guarded.add(posix_path)
        # Every SQL heredoc, including canonical expected function/constraint definitions, stays exact.
        pattern = r"<<<'([^']+)'\n(.*?)\n\s*\1"
        assert re.findall(pattern, old, re.S) == re.findall(pattern, current, re.S), p
        assert "getenv('N03_DISPOSABLE_LEASE') !== 'EXCLUSIVE_PG16_SYNTHETIC_ONLY'" in current
        assert "! PersistentInstaller::active() &&" in current
        restored = current.replace('use App\\Deployment\\PersistentInstaller;\n', '')
        restored = restored.replace('if (! PersistentInstaller::active() && (', 'if (', 1)
        restored = restored.replace("!== 'talibon_portal_test'))", "!== 'talibon_portal_test')", 1)
        restored = restored.replace('PersistentInstaller::database()', "'talibon_portal_test'")
        restored = restored.replace('PersistentInstaller::bootstrapRole()', "'postgres'")
        assert re.sub(r'\s+', '', old) == re.sub(r'\s+', '', restored), 'Unexpected migration change: '+str(p)
    else:
        assert old == current, p

policies = {
    'G1B_DISPOSABLE_PG16_ROLE_INSTALL_R1.sql':'g1b',
    'G2_DISPOSABLE_PG16_CUSTODY_ROLE_EXTENSION_R1.sql':'g2',
    'N03_DISPOSABLE_PG16_ROLE_INSTALL_R1.sql':'n03',
    'N03_G2B_DISPOSABLE_PG16_ROLE_INSTALL_R1.sql':'g2b',
    'N03_K2_DISPOSABLE_PG16_ROLE_INSTALL_R1.sql':'k2',
    'N03_G3_DISPOSABLE_PG16_READER_ROLE_INSTALL_R1.sql':'g3',
}
for name, stage in policies.items():
    path = 'tests/Manual/sql/'+name
    allowed.add(path)
    old = git('show', BASE+':'+path).decode()
    prefix, tail = old.split('END $guard$;', 1)
    body, suffix = tail.rsplit('COMMIT;', 1)
    passwords = re.findall(r"^SELECT format\('ALTER ROLE.*\\gexec\n", body, re.M)
    body = re.sub(r"^SELECT format\('ALTER ROLE.*\\gexec\n", '', body, flags=re.M)
    body = re.sub(r'^(GRANT|REVOKE) (.*) ON DATABASE talibon_portal_test (.*);$',
                  lambda m: "DO $database_acl$ BEGIN EXECUTE format('"+m[1]+' '+m[2]+" ON DATABASE %I "+m[3]+"', current_database()); END $database_acl$;", body, flags=re.M)
    assert Path('database/deployment/'+stage+'.sql').read_text(encoding='utf-8') == '-- Shared privilege policy; entrypoints validate target and prerequisites.\n'+body.lstrip()
    assert Path(path).read_text(encoding='utf-8') == prefix+'END $guard$;\n\n\\ir ../../../database/deployment/'+stage+'.sql\n'+''.join(passwords)+'\nCOMMIT;'+suffix

allowed.update('database/deployment/'+stage+'.sql' for stage in [*policies.values(), 'finalize', 'registry'])
allowed.add('database/deployment/security-contract.json')
allowed.update(p.as_posix() for p in Path('database/deployment/security-contract').glob('*.json'))
allowed.update(hotfix_paths | ci_successor_paths | PLANNING_MAPS_PATHS | PARITY_PATHS | PILOT_READINESS_PATHS | OPERATIONAL_UX_PATHS | CALENDAR_START_SYNC_PATHS | CALENDAR_MANAGEMENT_PATHS | CALENDAR_CLOSE_SYNC_PATHS | DUAL_START_SYNC_PATHS | OFFICE_ENROLLMENT_PATHS | MAYOR_LIFECYCLE_PATHS | WORK_REQUESTS_CYCLE2_PATHS | INSTITUTIONAL_DMS_PATHS | OPERATIONAL_UX_SIMPLIFICATION_PATHS | DRRAS_CYCLE4_PATHS)
assert changed <= allowed | guarded | {p for p in changed if p.startswith('.forge/')}, changed-allowed-guarded
for path in ['composer.json', 'package.json', 'package-lock.json']:
    assert git('show', BASE+':'+path) == Path(path).read_bytes(), path

# Verify composer.lock only contains the authorized security refreshes (0 removals).
AUTHORIZED_COMPOSER_SECURITY_PACKAGES = {
    'guzzlehttp/guzzle',
    'guzzlehttp/promises',
    'guzzlehttp/psr7',
    'laravel/framework',
    'laravel/pint',
    'league/commonmark',
    'nesbot/carbon',
    'symfony/polyfill-time',
    'graham-campbell/result-type',
    'phpoption/phpoption',
    'symfony/error-handler',
    'symfony/http-foundation',
    'symfony/http-kernel',
    'symfony/mailer',
    'symfony/mime',
    'symfony/routing',
    'vlucas/phpdotenv',
}
base_lock = json.loads(git('show', BASE+':composer.lock').decode('utf-8'))
head_lock = json.loads(Path('composer.lock').read_text(encoding='utf-8'))
for section in ('packages', 'packages-dev'):
    base_pkgs = {p['name']: p['version'] for p in base_lock.get(section, [])}
    head_pkgs = {p['name']: p['version'] for p in head_lock.get(section, [])}
    removed = set(base_pkgs) - set(head_pkgs)
    assert not removed, f'Unexpected composer.lock removals in {section}: {removed}'
    delta = {name for name, ver in head_pkgs.items() if base_pkgs.get(name) != ver}
    unexpected_pkgs = delta - AUTHORIZED_COMPOSER_SECURITY_PACKAGES
    assert not unexpected_pkgs, f'Unexpected composer.lock package changes in {section}: {unexpected_pkgs}'
print('Persistent successor: bounded paths, unchanged SQL contracts/disposable guards and authorized security lockfile PASS')

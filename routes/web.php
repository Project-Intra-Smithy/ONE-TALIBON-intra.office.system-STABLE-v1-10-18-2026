<?php

use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\AdminEmployeeRegistrationController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\Auth\AccountSecurityController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\MfaChallengeController;
use App\Http\Controllers\Auth\MfaEnrollmentController;
use App\Http\Controllers\Auth\MfaSecurityController;
use App\Http\Controllers\Auth\PasswordChangeController;
use App\Http\Controllers\CalendarAuthorityController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CalendarManualEventController;
use App\Http\Controllers\CorrespondenceLifecycleController;
use App\Http\Controllers\CorrespondenceWorkspaceActionController;
use App\Http\Controllers\CorrespondenceWorkspaceController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\DocumentCenterController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\EmployeeAttendanceController;
use App\Http\Controllers\EmployeeDirectoryController;
use App\Http\Controllers\EmployeeDirectoryProfileController;
use App\Http\Controllers\EmployeePresenceController;
use App\Http\Controllers\InstitutionalDmsController;
use App\Http\Controllers\LegislativeRecordController;
use App\Http\Controllers\LegislativeWorkspaceController;
use App\Http\Controllers\MayorOfficeController;
use App\Http\Controllers\MayorOfficeLiveController;
use App\Http\Controllers\MemorandumController;
use App\Http\Controllers\Messaging\ListMessagesController;
use App\Http\Controllers\Messaging\StoreMessageController;
use App\Http\Controllers\NotificationFeedController;
use App\Http\Controllers\OperationsMonitoringController;
use App\Http\Controllers\OriginDeliveryExceptionController;
use App\Http\Controllers\Planning\DesignatedPlanningStaffController;
use App\Http\Controllers\Planning\DevelopmentPlanController;
use App\Http\Controllers\Planning\PlanningAttachmentController;
use App\Http\Controllers\Planning\PlanningCustodyController;
use App\Http\Controllers\Planning\PlanningMapController;
use App\Http\Controllers\Planning\PpaController;
use App\Http\Controllers\PlatformNotificationController;
use App\Http\Controllers\PortalSearchController;
use App\Http\Controllers\PropertyController;
use App\Http\Controllers\PropertyLifecycleController;
use App\Http\Controllers\PublicPortalController;
use App\Http\Controllers\RecordsController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\StaffActivationController;
use App\Http\Controllers\Tasks\IndividualTaskController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\TransactionLiveController;
use App\Http\Controllers\TransactionReviewEntryController;
use App\Http\Controllers\TravelOrderController;
use App\Http\Controllers\WorkRequestValidationDelegateController;
use App\Http\Middleware\DenyUnapprovedMessaging;
use App\Http\Middleware\DenyUnverifiedCorrespondenceMutations;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', [PublicPortalController::class, 'home'])->name('public.home');

Route::middleware('guest')->group(function (): void {
    Route::get('/activate-account', [StaffActivationController::class, 'show'])->name('public.activate-account');
    Route::post('/activate-account', [StaffActivationController::class, 'redeem'])->middleware('throttle:6,1')->name('public.activate-account.redeem');
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
});

Route::middleware(['auth', 'active', 'mfa.subject'])->group(function (): void {
    Route::get('/security/mfa/enroll', [MfaEnrollmentController::class, 'create'])->name('mfa.enroll');
    Route::post('/security/mfa/enroll', [MfaEnrollmentController::class, 'confirm'])->name('mfa.enroll.confirm');
    Route::get('/security/mfa/challenge', [MfaChallengeController::class, 'create'])->name('mfa.challenge');
    Route::post('/security/mfa/challenge', [MfaChallengeController::class, 'store'])->name('mfa.challenge.verify');
});

Route::middleware(['auth', 'active', 'mfa.subject', 'mfa.assured'])->group(function (): void {
    Route::get('/security/mfa', [MfaSecurityController::class, 'index'])->name('mfa.settings');
    Route::get('/security/mfa/recovery-codes', [MfaSecurityController::class, 'recovery'])->name('mfa.recovery.show');
    Route::post('/security/mfa/recovery-codes', [MfaSecurityController::class, 'regenerateRecoveryCodes'])->name('mfa.recovery.regenerate');
    Route::post('/security/mfa/reset', [MfaSecurityController::class, 'reset'])->name('mfa.reset');
    Route::delete('/security/mfa', [MfaSecurityController::class, 'disable'])->name('mfa.disable');
});

Route::middleware(['auth', 'active', 'mfa.assured'])->group(function (): void {
    Route::get('/security/account', AccountSecurityController::class)->name('account.security');
    Route::put('/security/password', PasswordChangeController::class)->name('password.change');
    Route::get('/admin', AdminDashboardController::class)->name('admin.index');
    Route::post('/admin/employees', [AdminEmployeeRegistrationController::class, 'store'])->name('admin.employees.store');
    Route::post('/admin/accounts', [StaffActivationController::class, 'store'])->name('admin.accounts.store');
    Route::post('/admin/invitations', [StaffActivationController::class, 'store'])->name('admin.invitations.store');
    Route::post('/admin/invitations/{invitation}/revoke', [StaffActivationController::class, 'revoke'])->whereNumber('invitation')->name('admin.invitations.revoke');
    Route::post('/admin/accounts/{user}/suspend', [StaffActivationController::class, 'suspend'])->whereNumber('user')->name('admin.accounts.suspend');
    Route::post('/admin/accounts/{user}/reactivate', [StaffActivationController::class, 'reactivate'])->whereNumber('user')->name('admin.accounts.reactivate');
    Route::post('/admin/accounts/{user}/recovery', [StaffActivationController::class, 'recover'])->whereNumber('user')->name('admin.accounts.recovery');
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/my-department', [DepartmentController::class, 'myWorkspace'])->name('my-department.index');
    Route::get('/my-tasks', fn () => Inertia::render('Tasks/Index'))->name('my-tasks.index');
    Route::get('/portal-search', PortalSearchController::class)->name('portal-search.index');
    Route::get('/documents', DocumentCenterController::class)->name('document-center.index');
    Route::prefix('documents/managed')->name('documents.managed.')->middleware('throttle:60,1')->group(function (): void {
        Route::post('/collections', [InstitutionalDmsController::class, 'storeCollection'])->name('collections.store');
        Route::post('/collections/{collection}/archive', [InstitutionalDmsController::class, 'archiveCollection'])->whereUuid('collection')->name('collections.archive');
        Route::post('/collections/{collection}/restore', [InstitutionalDmsController::class, 'restoreCollection'])->whereUuid('collection')->name('collections.restore');
        Route::post('/collections/{collection}/folders', [InstitutionalDmsController::class, 'storeFolder'])->whereUuid('collection')->name('folders.store');
        Route::post('/workspaces/{scope}/folders', [InstitutionalDmsController::class, 'storeWorkspaceFolder'])->whereIn('scope', ['department', 'municipal'])->name('workspaces.folders.store');
        Route::put('/folders/{folder}', [InstitutionalDmsController::class, 'renameFolder'])->whereUuid('folder')->name('folders.rename');
        Route::post('/folders/{folder}/move', [InstitutionalDmsController::class, 'moveFolder'])->whereUuid('folder')->name('folders.move');
        Route::post('/folders/{folder}/archive', [InstitutionalDmsController::class, 'archiveFolder'])->whereUuid('folder')->name('folders.archive');
        Route::post('/folders/{folder}/restore', [InstitutionalDmsController::class, 'restoreFolder'])->whereUuid('folder')->name('folders.restore');
        Route::post('/collections/{collection}/documents', [InstitutionalDmsController::class, 'storeDocument'])->whereUuid('collection')->name('documents.store');
        Route::post('/workspaces/{scope}/documents', [InstitutionalDmsController::class, 'storeWorkspaceDocument'])->whereIn('scope', ['department', 'municipal'])->name('workspaces.documents.store');
        Route::put('/documents/{document}', [InstitutionalDmsController::class, 'updateDocument'])->whereUuid('document')->name('documents.update');
        Route::post('/documents/{document}/move', [InstitutionalDmsController::class, 'moveDocument'])->whereUuid('document')->name('documents.move');
        Route::post('/documents/{document}/versions', [InstitutionalDmsController::class, 'storeVersion'])->whereUuid('document')->name('documents.versions.store');
        Route::post('/documents/{document}/archive', [InstitutionalDmsController::class, 'archiveDocument'])->whereUuid('document')->name('documents.archive');
        Route::post('/documents/{document}/restore', [InstitutionalDmsController::class, 'restoreDocument'])->whereUuid('document')->name('documents.restore');
        Route::get('/versions/{version}/download', [InstitutionalDmsController::class, 'downloadVersion'])->whereUuid('version')->name('versions.download');
        Route::get('/versions/{version}/preview', [InstitutionalDmsController::class, 'previewVersion'])->whereUuid('version')->name('versions.preview');
        Route::post('/custodians', [InstitutionalDmsController::class, 'storeCustodian'])->name('custodians.store');
        Route::post('/custodians/{custodian}/revoke', [InstitutionalDmsController::class, 'revokeCustodian'])->whereNumber('custodian')->name('custodians.revoke');
    });
    Route::get('/departments', DepartmentController::class)->name('departments.index');
    Route::get('/employees', EmployeeDirectoryController::class)->name('employees.index');
    Route::get('/employees/{employee}', EmployeeDirectoryProfileController::class)->name('employees.show');
    Route::get('/calendar', CalendarController::class)->name('calendar.index');
    Route::prefix('calendar')->name('calendar.')->middleware('throttle:60,1')->group(function (): void {
        Route::post('/events', [CalendarManualEventController::class, 'store'])->name('events.store');
        Route::put('/events/{event}', [CalendarManualEventController::class, 'update'])->whereNumber('event')->name('events.update');
        Route::delete('/events/{event}', [CalendarManualEventController::class, 'destroy'])->whereNumber('event')->name('events.destroy');
        Route::post('/events/{event}/archive', [CalendarManualEventController::class, 'archive'])->whereNumber('event')->name('events.archive');
        Route::post('/events/{event}/restore', [CalendarManualEventController::class, 'restore'])->whereNumber('event')->name('events.restore');
        Route::post('/authorities', [CalendarAuthorityController::class, 'store'])->name('authorities.store');
        Route::delete('/authorities/{authority}', [CalendarAuthorityController::class, 'destroy'])->whereNumber('authority')->name('authorities.destroy');
    });

    // W03: same-origin session-authenticated *individual* Task JSON surface.
    // This group already enforces auth, active account and MFA assurance.
    Route::prefix('tasks')->name('tasks.')->middleware('throttle:60,1')->group(function (): void {
        Route::get('/', [IndividualTaskController::class, 'index'])->name('index');
        Route::post('/', [IndividualTaskController::class, 'store'])->name('store');
        Route::get('/{task}', [IndividualTaskController::class, 'show'])->whereNumber('task')->name('show');
        Route::post('/{task}/start', [IndividualTaskController::class, 'start'])->whereNumber('task')->name('start');
        Route::post('/{task}/complete', [IndividualTaskController::class, 'complete'])->whereNumber('task')->name('complete');
    });
    Route::get('/operations', OperationsMonitoringController::class)->name('operations.index');

    Route::get('/announcements', fn () => Inertia::render('Announcements/Index'))->name('announcements.index');
    Route::get('/meetings', fn () => Inertia::render('Meetings/Index'))->name('meetings.index');
    Route::get('/messages', fn () => Inertia::render('Messages/Index'))->middleware(DenyUnapprovedMessaging::class)->name('messages.index');
    Route::get('/messages/feed', ListMessagesController::class)->middleware(DenyUnapprovedMessaging::class)->name('messages.feed.index');
    Route::post('/messages/feed', StoreMessageController::class)
        ->middleware([DenyUnapprovedMessaging::class, 'throttle:60,1'])
        ->name('messages.feed.store');
    Route::get('/local-special-bodies', fn () => Inertia::render('LocalBodies/Index'))->name('local-special-bodies.index');
    Route::get('/development-plans', [DevelopmentPlanController::class, 'index'])->name('development-plans.index');
    Route::post('/development-plans', [DevelopmentPlanController::class, 'store'])->name('development-plans.store');
    Route::put('/development-plans/{plan}', [DevelopmentPlanController::class, 'update'])->whereNumber('plan')->name('development-plans.update');
    Route::post('/development-plans/{plan}/status', [DevelopmentPlanController::class, 'updateStatus'])->whereNumber('plan')->name('development-plans.status');
    Route::delete('/development-plans/{plan}', [DevelopmentPlanController::class, 'destroy'])->whereNumber('plan')->name('development-plans.destroy');

    Route::get('/ppas', [PpaController::class, 'index'])->name('ppas.index');
    Route::get('/ppas/export/csv', [PpaController::class, 'exportCsv'])->name('ppas.export.csv');
    Route::post('/ppas', [PpaController::class, 'store'])->name('ppas.store');
    Route::put('/ppas/{ppa}', [PpaController::class, 'update'])->whereNumber('ppa')->name('ppas.update');
    Route::post('/ppas/{ppa}/status', [PpaController::class, 'updateStatus'])->whereNumber('ppa')->name('ppas.status');
    Route::delete('/ppas/{ppa}', [PpaController::class, 'destroy'])->whereNumber('ppa')->name('ppas.destroy');

    Route::get('/planning-maps', [PlanningMapController::class, 'index'])->name('planning-maps.index');
    Route::post('/planning-maps', [PlanningMapController::class, 'store'])->name('planning-maps.store');
    Route::put('/planning-maps/{planningMap}', [PlanningMapController::class, 'update'])->whereNumber('planningMap')->name('planning-maps.update');
    Route::post('/planning-maps/{planningMap}/status', [PlanningMapController::class, 'updateStatus'])->whereNumber('planningMap')->name('planning-maps.status');
    Route::delete('/planning-maps/{planningMap}', [PlanningMapController::class, 'destroy'])->whereNumber('planningMap')->name('planning-maps.destroy');

    Route::post('/planning/designated-staff', [DesignatedPlanningStaffController::class, 'store'])->name('planning.designated-staff.store');
    Route::put('/planning/designated-staff/{staff}', [DesignatedPlanningStaffController::class, 'update'])->whereNumber('staff')->name('planning.designated-staff.update');
    Route::delete('/planning/designated-staff/{staff}', [DesignatedPlanningStaffController::class, 'destroy'])->whereNumber('staff')->name('planning.designated-staff.destroy');

    Route::get('/planning/attachment-custody', [PlanningCustodyController::class, 'index'])->name('planning.custody.index');
    Route::post('/planning/attachment-custody/{attachment}/reconcile', [PlanningCustodyController::class, 'reconcile'])->whereUuid('attachment')->name('planning.custody.reconcile');
    Route::post('/planning/attachments', [PlanningAttachmentController::class, 'store'])->name('planning.attachments.store');
    Route::get('/planning/attachments/{attachment}/preview', [PlanningAttachmentController::class, 'preview'])->whereUuid('attachment')->name('planning.attachments.preview');
    Route::get('/planning/attachments/{attachment}/download', [PlanningAttachmentController::class, 'download'])->whereUuid('attachment')->name('planning.attachments.download');
    Route::delete('/planning/attachments/{attachment}', [PlanningAttachmentController::class, 'destroy'])->whereUuid('attachment')->name('planning.attachments.destroy');

    Route::get('/procurement', fn () => Inertia::render('MunicipalSystems/Index', ['referenceSurface' => 'procurement']))->name('procurement.reference');
    Route::get('/municipal-systems', fn () => Inertia::render('MunicipalSystems/Index'))->name('municipal-systems.index');

    Route::get('/correspondence', CorrespondenceWorkspaceController::class)->name('correspondence.index');
    Route::get('/records', RecordsController::class)->name('records.index');
    Route::get('/documents/{document}/download', [DocumentController::class, 'download'])->name('documents.download');
    Route::get('/documents/{document}/preview', [DocumentController::class, 'preview'])->name('documents.preview');
    Route::get('/travel-orders', [TravelOrderController::class, 'index'])->name('travel-orders.index');
    Route::get('/travel-orders/create', [TravelOrderController::class, 'create'])->name('travel-orders.create');
    Route::post('/travel-orders', [TravelOrderController::class, 'store'])->name('travel-orders.store');
    Route::get('/travel-orders/{travelOrder}', [TravelOrderController::class, 'show'])->name('travel-orders.show');
    Route::post('/travel-orders/{travelOrder}/status', [TravelOrderController::class, 'updateStatus'])->name('travel-orders.status');
    Route::get('/correspondence/{correspondence}/workspace', [CorrespondenceWorkspaceController::class, 'show'])->name('correspondence.workspace.show');
    Route::post('/correspondence/{correspondence}/workspace/register', [CorrespondenceWorkspaceActionController::class, 'register'])->middleware(DenyUnverifiedCorrespondenceMutations::class)->name('correspondence.workspace.register');
    Route::post('/correspondence/{correspondence}/workspace/classify', [CorrespondenceWorkspaceActionController::class, 'classify'])->middleware(DenyUnverifiedCorrespondenceMutations::class)->name('correspondence.workspace.classify');
    Route::post('/correspondence/{correspondence}/workspace/route', [CorrespondenceWorkspaceActionController::class, 'route'])->middleware(DenyUnverifiedCorrespondenceMutations::class)->name('correspondence.workspace.route');
    Route::post('/correspondence/{correspondence}/workspace/act', [CorrespondenceWorkspaceActionController::class, 'act'])->middleware(DenyUnverifiedCorrespondenceMutations::class)->name('correspondence.workspace.act');
    Route::get('/correspondence/{correspondence}', [CorrespondenceLifecycleController::class, 'show'])->name('correspondence.show');
    Route::post('/correspondence/{correspondence}/register', [CorrespondenceLifecycleController::class, 'register'])->middleware(DenyUnverifiedCorrespondenceMutations::class)->name('correspondence.register');
    Route::post('/correspondence/{correspondence}/classify', [CorrespondenceLifecycleController::class, 'classify'])->middleware(DenyUnverifiedCorrespondenceMutations::class)->name('correspondence.classify');
    Route::post('/correspondence/{correspondence}/route', [CorrespondenceLifecycleController::class, 'route'])->middleware(DenyUnverifiedCorrespondenceMutations::class)->name('correspondence.route');
    Route::post('/correspondence/{correspondence}/act', [CorrespondenceLifecycleController::class, 'act'])->middleware(DenyUnverifiedCorrespondenceMutations::class)->name('correspondence.act');

    Route::get('/property', [PropertyController::class, 'index'])->name('property.index');
    Route::post('/property', [PropertyController::class, 'store'])->name('property.store');
    Route::post('/property/{asset}/assign', [PropertyController::class, 'assign'])->name('property.assign');
    Route::post('/property/{asset}/return', [PropertyController::class, 'returnAsset'])->name('property.return');
    Route::get('/property/lifecycle', [PropertyLifecycleController::class, 'index'])->name('property.lifecycle.index');
    Route::post('/property/{asset}/maintenance', [PropertyLifecycleController::class, 'startMaintenance'])->name('property.maintenance.start');
    Route::post('/property/maintenance/{record}/complete', [PropertyLifecycleController::class, 'completeMaintenance'])->name('property.maintenance.complete');
    Route::post('/property/inventory', [PropertyLifecycleController::class, 'startInventory'])->name('property.inventory.start');
    Route::post('/property/inventory/{session}/assets/{asset}/scan', [PropertyLifecycleController::class, 'scanInventory'])->name('property.inventory.scan');
    Route::post('/property/inventory/{session}/close', [PropertyLifecycleController::class, 'closeInventory'])->name('property.inventory.close');
    Route::post('/property/{asset}/reconcile', [PropertyLifecycleController::class, 'reconcile'])->name('property.reconcile');
    Route::post('/property/{asset}/disposal', [PropertyLifecycleController::class, 'recommendDisposal'])->name('property.disposal.recommend');
    Route::post('/property/disposals/{disposal}/decision', [PropertyLifecycleController::class, 'decideDisposal'])->name('property.disposal.decide');

    Route::get('/reports', [ReportsController::class, 'index'])->name('reports.index');
    Route::get('/reports/export/{report}', [ReportsController::class, 'export'])->name('reports.export');

    Route::get('/notifications/feed', NotificationFeedController::class)->name('notifications.feed');
    Route::post('/notifications/{notification}/read', [PlatformNotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('/notifications/{notification}/acknowledge', [PlatformNotificationController::class, 'acknowledge'])->name('notifications.acknowledge');

    // Synthetic-approved origin-office delivery exception follow-up. Actual
    // municipal owner/designations remain held pending HRMO/Records approval.
    Route::get('/work-requests/origin-delivery-exceptions', [OriginDeliveryExceptionController::class, 'index'])
        ->name('origin-delivery-exceptions.index');
    Route::post('/work-requests/origin-delivery-exceptions/{exception}/actions', [OriginDeliveryExceptionController::class, 'act'])
        ->middleware('throttle:30,1')->whereNumber('exception')->name('origin-delivery-exceptions.act');
    Route::post('/work-requests/validation-delegates', [WorkRequestValidationDelegateController::class, 'store'])
        ->middleware('throttle:60,1')->name('work-requests.validation-delegates.store');
    Route::delete('/work-requests/validation-delegates/{delegate}', [WorkRequestValidationDelegateController::class, 'destroy'])
        ->middleware('throttle:60,1')->whereNumber('delegate')->name('work-requests.validation-delegates.destroy');

    Route::get('/transactions', [TransactionController::class, 'index'])->name('transactions.index');
    Route::get('/transactions/create', [TransactionController::class, 'create'])->name('transactions.create');
    Route::post('/transactions', [TransactionController::class, 'store'])->name('transactions.store');
    Route::get('/transactions/{transaction}/live', TransactionLiveController::class)->name('transactions.live');
    Route::get('/transactions/{transaction}/evidence', [TransactionLiveController::class, 'evidence'])->name('transactions.evidence');
    Route::get('/transactions/{transaction}', [TransactionController::class, 'show'])->name('transactions.show');
    Route::post('/transactions/{transaction}/transition', [TransactionController::class, 'transition'])->name('transactions.transition');
    Route::post('/transactions/{transaction}/review-entries', [TransactionReviewEntryController::class, 'store'])->name('transactions.review-entries.store');

    Route::get('/mayor-office/live', MayorOfficeLiveController::class)->name('mayor-office.live');
    Route::get('/mayor-office', MayorOfficeController::class)->name('mayor-office');

    Route::get('/memoranda', [MemorandumController::class, 'index'])->name('memoranda.index');
    Route::get('/memoranda/create', [MemorandumController::class, 'create'])->name('memoranda.create');
    Route::post('/memoranda', [MemorandumController::class, 'store'])->name('memoranda.store');
    Route::get('/memoranda/{memorandum}', [MemorandumController::class, 'show'])->name('memoranda.show');
    Route::post('/memoranda/{memorandum}/acknowledge', [MemorandumController::class, 'acknowledge'])->name('memoranda.acknowledge');

    Route::get('/legislation', [LegislativeRecordController::class, 'index'])->name('legislation.index');
    Route::get('/legislation/create', [LegislativeRecordController::class, 'create'])->name('legislation.create');
    Route::post('/legislation', [LegislativeRecordController::class, 'store'])->name('legislation.store');
    Route::get('/legislation/{record}', [LegislativeRecordController::class, 'show'])->name('legislation.show');
    Route::get('/legislative-workspace', [LegislativeWorkspaceController::class, 'index'])->name('legislative.workspace');
    Route::post('/legislative-workspace/sessions', [LegislativeWorkspaceController::class, 'store'])->name('legislative.sessions.store');
    Route::post('/legislative-workspace/sessions/{session}/agenda', [LegislativeWorkspaceController::class, 'addAgenda'])->name('legislative.sessions.agenda.store');

    // Active people scope only. Historical HRIS code remains archived and unrouted.
    Route::get('/hris', fn () => redirect()->route('employees.index'))->name('hris');
    Route::get('/hris/attendance', EmployeeAttendanceController::class)->name('hris.attendance');
    Route::post('/employees/presence', EmployeePresenceController::class)
        ->middleware('throttle:12,1')->name('employees.presence');

    Route::get('/audit', AuditController::class)->name('audit');
});

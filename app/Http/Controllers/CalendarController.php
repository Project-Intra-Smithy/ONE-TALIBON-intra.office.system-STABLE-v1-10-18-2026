<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\CalendarManualEventAccess;
use App\Services\CalendarWorkspaceQueryService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CalendarController extends Controller
{
    public function __invoke(
        Request $request,
        CalendarWorkspaceQueryService $calendar,
        CalendarManualEventAccess $manualAccess,
    ): Response {
        $requestedView = $request->query('view');
        $requestedDate = $request->query('date');
        $requestedSection = $request->query('section');
        $section = is_string($requestedSection) && in_array($requestedSection, ['calendar', 'history', 'archive'], true)
            ? $requestedSection
            : 'calendar';

        $search = is_string($request->query('search')) ? trim((string) $request->query('search')) : '';
        $from = is_string($request->query('from')) ? trim((string) $request->query('from')) : '';
        $to = is_string($request->query('to')) ? trim((string) $request->query('to')) : '';
        $hasScopesParam = $request->query->has('scopes');
        $rawScopes = $request->query('scopes');
        if (! $hasScopesParam) {
            $scopes = ['municipality', 'office', 'personal'];
        } elseif (! is_string($rawScopes) || $rawScopes === '' || $rawScopes === 'none') {
            $scopes = [];
        } else {
            $scopes = array_values(array_intersect(explode(',', $rawScopes), ['municipality', 'office', 'personal']));
        }
        $historyPage = max(1, (int) $request->query('history_page', 1));
        $archivePage = max(1, (int) $request->query('archive_page', 1));

        $user = $request->user();
        $workspace = $calendar->workspace(
            $user,
            is_string($requestedView) ? $requestedView : null,
            is_string($requestedDate) ? $requestedDate : null,
        );

        $recordFilters = [
            'search' => $search,
            'from' => $from,
            'to' => $to,
            'scopes' => $scopes,
        ];

        $abilities = $manualAccess->abilities($user);

        return Inertia::render('Calendar/Index', [
            ...$workspace,
            'section' => $section,
            'recordFilters' => $recordFilters,
            'historyRecords' => $calendar->records($user, 'history', [...$recordFilters, 'page' => $historyPage], includeItems: $section === 'history'),
            'archiveRecords' => $calendar->records($user, 'archive', [...$recordFilters, 'page' => $archivePage], includeItems: $section === 'archive'),
            'calendarPermissions' => $abilities,
            'calendarDelegations' => $manualAccess->departmentDelegationWorkspace($user),
            'calendarGlobalAssignment' => $abilities['can_admin_global_assignments']
                ? $manualAccess->globalAssignmentWorkspace($user)
                : null,
        ]);
    }
}

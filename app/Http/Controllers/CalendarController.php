<?php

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
        $user = $request->user();
        $workspace = $calendar->workspace(
            $user,
            is_string($requestedView) ? $requestedView : null,
            is_string($requestedDate) ? $requestedDate : null,
        );

        return Inertia::render('Calendar/Index', [
            ...$workspace,
            'calendarPermissions' => $manualAccess->abilities($user),
            'calendarDelegations' => $manualAccess->delegationWorkspace($user),
        ]);
    }
}

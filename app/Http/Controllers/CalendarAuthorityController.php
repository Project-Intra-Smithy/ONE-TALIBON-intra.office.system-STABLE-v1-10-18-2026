<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CalendarAuthority;
use App\Services\AuditLogger;
use App\Services\CalendarManualEventAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class CalendarAuthorityController extends Controller
{
    public function __construct(
        private readonly CalendarManualEventAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'authority_type' => ['required', Rule::in([
                CalendarAuthority::TYPE_DEPARTMENT_MANAGER,
                CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER,
            ])],
            'user_id' => ['required', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $grant = $this->access->authorizeGrant(
            $request->user(),
            $data['authority_type'],
            (int) $data['user_id'],
        );

        DB::transaction(function () use ($data, $grant): void {
            $exists = CalendarAuthority::query()
                ->active()
                ->where('user_id', $grant['target']['user_id'])
                ->where('authority_type', $data['authority_type'])
                ->when(
                    $grant['department_id'] === null,
                    fn ($q) => $q->whereNull('department_id'),
                    fn ($q) => $q->where('department_id', $grant['department_id']),
                )
                ->lockForUpdate()
                ->exists();

            if ($exists) {
                abort(422, 'Selected employee already holds this active calendar authority.');
            }

            $authority = CalendarAuthority::query()->create([
                'user_id' => $grant['target']['user_id'],
                'authority_type' => $data['authority_type'],
                'department_id' => $grant['department_id'],
                'granted_by_user_id' => $grant['actor']['user_id'],
                'granted_at' => now(),
                'notes' => isset($data['notes']) && trim($data['notes']) !== '' ? trim($data['notes']) : null,
            ]);

            $scopeLabel = $data['authority_type'] === CalendarAuthority::TYPE_DEPARTMENT_MANAGER
                ? 'department calendar manager ('.($grant['actor']['office_code'] ?? 'office').')'
                : 'municipal calendar publisher';

            $this->audit->record(
                $grant['actor']['user'],
                'calendar.authority.granted',
                "Granted {$scopeLabel} authority to user #{$grant['target']['user_id']}.",
                'allowed',
                'calendar_authority',
                $authority->id,
            );
        });

        return redirect()->route('calendar.index')->with('success', 'Calendar authority granted.');
    }

    public function destroy(Request $request, CalendarAuthority $authority): RedirectResponse
    {
        DB::transaction(function () use ($request, $authority): void {
            $locked = CalendarAuthority::query()->lockForUpdate()->findOrFail($authority->getKey());
            $actor = $this->access->authorizeRevoke($request->user(), $locked);

            // Preserve revocation record for auditability; never hard-delete.
            $locked->update([
                'revoked_at' => now(),
                'revoked_by_user_id' => $actor['user_id'],
            ]);

            $scopeLabel = $locked->authority_type === CalendarAuthority::TYPE_DEPARTMENT_MANAGER
                ? 'department calendar manager ('.($actor['office_code'] ?? 'office').')'
                : 'municipal calendar publisher';

            $this->audit->record(
                $actor['user'],
                'calendar.authority.revoked',
                "Revoked {$scopeLabel} authority from user #{$locked->user_id}.",
                'allowed',
                'calendar_authority',
                $locked->id,
            );
        });

        return redirect()->route('calendar.index')->with('success', 'Calendar authority revoked.');
    }
}

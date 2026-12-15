<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CalendarEvent;
use App\Services\AuditLogger;
use App\Services\CalendarManualEventAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CalendarManualEventController extends Controller
{
    public function __construct(
        private readonly CalendarManualEventAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, requireRevision: false);
        [$startsAt, $endsAt, $allDay] = $this->normalizeSchedule($data);

        $scope = match ($data['scope']) {
            'office' => 'department',
            'municipality' => 'municipality',
            default => 'personal',
        };

        DB::transaction(function () use ($request, $data, $scope, $startsAt, $endsAt, $allDay): void {
            $actor = $this->access->authorizeCreate($request->user(), $data['scope'], lock: true);

            $event = CalendarEvent::query()->create([
                'event_key' => 'manual-'.Str::uuid(),
                'event_type' => 'manual_event',
                'source_domain' => 'calendar_manual',
                'source_type' => null,
                'source_id' => null,
                'scope' => $scope,
                'department_id' => $scope === 'department' ? $actor['office_id'] : null,
                'user_id' => $scope === 'personal' ? $actor['user_id'] : null,
                'title' => trim($data['title']),
                'description' => isset($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null,
                'priority' => $data['priority'] ?? 'normal',
                'location' => isset($data['location']) && trim($data['location']) !== '' ? trim($data['location']) : null,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'all_day' => $allDay,
                'action_url' => null,
                'status' => 'scheduled',
                'revision' => 1,
                'created_by_user_id' => $actor['user_id'],
                'updated_by_user_id' => $actor['user_id'],
            ]);

            $this->audit->record(
                $actor['user'],
                'calendar.manual.created',
                $this->auditSummary('Created', $event, $actor['office_code']),
                'allowed',
                'calendar_event',
                $event->id,
            );
        });

        return redirect()->route('calendar.index', [
            'view' => $this->preserveView($request),
            'date' => $startsAt->setTimezone($this->timezone())->toDateString(),
        ])->with('success', 'Calendar event created.');
    }

    public function update(Request $request, CalendarEvent $event): RedirectResponse
    {
        $data = $this->validated($request, requireRevision: true);
        [$startsAt, $endsAt, $allDay] = $this->normalizeSchedule($data);

        DB::transaction(function () use ($request, $event, $data, $startsAt, $endsAt, $allDay): void {
            $locked = CalendarEvent::query()->lockForUpdate()->findOrFail($event->getKey());
            $actor = $this->access->authorizeMutation($request->user(), $locked, lock: true);

            $expectedScope = match ($locked->scope) {
                'department' => 'office',
                'municipality' => 'municipality',
                default => 'personal',
            };
            abort_unless($data['scope'] === $expectedScope, 422, 'Calendar scope cannot be changed.');

            $this->assertRevisionMatch($request, $locked, (int) $data['revision']);

            $locked->update([
                'title' => trim($data['title']),
                'description' => isset($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null,
                'priority' => $data['priority'] ?? 'normal',
                'location' => isset($data['location']) && trim($data['location']) !== '' ? trim($data['location']) : null,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'all_day' => $allDay,
                'revision' => ((int) $locked->revision) + 1,
                'updated_by_user_id' => $actor['user_id'],
            ]);

            $this->audit->record(
                $actor['user'],
                'calendar.manual.updated',
                $this->auditSummary('Updated', $locked, $actor['office_code']),
                'allowed',
                'calendar_event',
                $locked->id,
            );
        });

        return redirect()->route('calendar.index', [
            'view' => $this->preserveView($request),
            'date' => $startsAt->setTimezone($this->timezone())->toDateString(),
        ])->with('success', 'Calendar event updated.');
    }

    public function destroy(Request $request, CalendarEvent $event): RedirectResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'view' => ['nullable', Rule::in(['month', 'week', 'day', 'schedule'])],
        ]);

        $anchorDate = $event->starts_at
            ? CarbonImmutable::instance($event->starts_at)->setTimezone($this->timezone())->toDateString()
            : CarbonImmutable::now($this->timezone())->toDateString();

        DB::transaction(function () use ($request, $event, $data): void {
            $locked = CalendarEvent::query()->lockForUpdate()->findOrFail($event->getKey());
            $actor = $this->access->authorizeMutation($request->user(), $locked, lock: true);
            $this->assertRevisionMatch($request, $locked, (int) $data['revision']);

            // Preserve the event record for auditability; never hard-delete.
            $locked->update([
                'status' => 'cancelled',
                'revision' => ((int) $locked->revision) + 1,
                'cancelled_by_user_id' => $actor['user_id'],
                'cancelled_at' => now(),
                'updated_by_user_id' => $actor['user_id'],
            ]);

            $this->audit->record(
                $actor['user'],
                'calendar.manual.cancelled',
                $this->auditSummary('Cancelled', $locked, $actor['office_code']),
                'allowed',
                'calendar_event',
                $locked->id,
            );
        });

        return redirect()->route('calendar.index', [
            'view' => $this->preserveView($request),
            'date' => $anchorDate,
        ])->with('success', 'Calendar event cancelled.');
    }

    public function archive(Request $request, CalendarEvent $event): RedirectResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'section' => ['nullable', Rule::in(['calendar', 'history', 'archive'])],
        ]);

        DB::transaction(function () use ($request, $event, $data): void {
            $locked = CalendarEvent::query()->lockForUpdate()->findOrFail($event->getKey());
            $actor = $this->access->authorizeArchive($request->user(), $locked, lock: true);
            $this->assertRevisionMatch($request, $locked, (int) $data['revision']);

            $locked->update([
                'archived_at' => now(),
                'archived_by_user_id' => $actor['user_id'],
                'updated_by_user_id' => $actor['user_id'],
                'revision' => ((int) $locked->revision) + 1,
            ]);

            $this->audit->record(
                $actor['user'],
                'calendar.manual.archived',
                $this->auditSummary('Archived', $locked, $actor['office_code']),
                'allowed',
                'calendar_event',
                $locked->id,
            );
        });

        return redirect()->route('calendar.index', [
            'section' => $data['section'] ?? 'history',
        ])->with('success', 'Calendar event archived.');
    }

    public function restore(Request $request, CalendarEvent $event): RedirectResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'section' => ['nullable', Rule::in(['calendar', 'history', 'archive'])],
        ]);

        DB::transaction(function () use ($request, $event, $data): void {
            $locked = CalendarEvent::query()->lockForUpdate()->findOrFail($event->getKey());
            $actor = $this->access->authorizeRestore($request->user(), $locked, lock: true);
            $this->assertRevisionMatch($request, $locked, (int) $data['revision']);

            // Restore preserves original status, dates, ownership, and cancellation state.
            $locked->update([
                'archived_at' => null,
                'archived_by_user_id' => null,
                'updated_by_user_id' => $actor['user_id'],
                'revision' => ((int) $locked->revision) + 1,
            ]);

            $this->audit->record(
                $actor['user'],
                'calendar.manual.restored',
                $this->auditSummary('Restored', $locked, $actor['office_code']),
                'allowed',
                'calendar_event',
                $locked->id,
            );
        });

        return redirect()->route('calendar.index', [
            'section' => $data['section'] ?? 'archive',
        ])->with('success', 'Calendar event restored.');
    }

    private function assertRevisionMatch(Request $request, CalendarEvent $locked, int $expectedRevision): void
    {
        $currentRevision = (int) $locked->revision;
        if ($currentRevision === $expectedRevision) {
            return;
        }

        $message = "This calendar event was updated in another session (current revision {$currentRevision}). Reload the calendar to review the latest version before saving.";
        if ($request->header('X-Inertia')) {
            throw ValidationException::withMessages(['conflict' => $message]);
        }

        abort(409, $message);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $requireRevision): array
    {
        $rules = [
            'scope' => ['required', Rule::in(['personal', 'office', 'municipality'])],
            'title' => ['required', 'string', 'max:190'],
            'description' => ['nullable', 'string', 'max:2000'],
            'location' => ['nullable', 'string', 'max:255'],
            'priority' => ['nullable', Rule::in(['normal', 'high', 'urgent'])],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date'],
            'all_day' => ['nullable', 'boolean'],
            'view' => ['nullable', Rule::in(['month', 'week', 'day', 'schedule'])],
        ];

        if ($requireRevision) {
            $rules['revision'] = ['required', 'integer', 'min:1'];
        }

        return $request->validate($rules);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0:CarbonImmutable,1:?CarbonImmutable,2:bool}
     */
    private function normalizeSchedule(array $data): array
    {
        $timezone = $this->timezone();
        $allDay = (bool) ($data['all_day'] ?? false);
        $startsAt = CarbonImmutable::parse((string) $data['starts_at'], $timezone)->setTimezone($timezone);
        $endsAt = isset($data['ends_at']) && $data['ends_at'] !== null && $data['ends_at'] !== ''
            ? CarbonImmutable::parse((string) $data['ends_at'], $timezone)->setTimezone($timezone)
            : null;

        if ($allDay) {
            $startsAt = $startsAt->startOfDay();
            $endsAt = ($endsAt ?? $startsAt)->endOfDay();
        }

        if ($endsAt !== null && $endsAt->lessThan($startsAt)) {
            abort(422, 'Event end time must not precede start time.');
        }

        return [$startsAt, $endsAt, $allDay];
    }

    private function auditSummary(string $verb, CalendarEvent $event, ?string $officeCode): string
    {
        // Personal event details stay confidential and are never copied into audit summaries.
        if ($event->scope === 'personal') {
            return "{$verb} personal manual calendar event.";
        }

        if ($event->scope === 'department') {
            $officeLabel = $officeCode ? " ({$officeCode})" : '';

            return "{$verb} office manual calendar event{$officeLabel}: {$event->title}";
        }

        return "{$verb} municipal manual calendar event: {$event->title}";
    }

    private function preserveView(Request $request): string
    {
        $view = $request->input('view');

        return is_string($view) && in_array($view, ['month', 'week', 'day', 'schedule'], true)
            ? $view
            : 'month';
    }

    private function timezone(): string
    {
        return (string) config('app.timezone', 'Asia/Manila');
    }
}

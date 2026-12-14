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

final class CalendarManualEventController extends Controller
{
    public function __construct(
        private readonly CalendarManualEventAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $actor = $this->access->authorizeCreate($request->user(), $data['scope']);
        [$startsAt, $endsAt, $allDay] = $this->normalizeSchedule($data);

        $scope = match ($data['scope']) {
            'office' => 'department',
            'municipality' => 'municipality',
            default => 'personal',
        };

        $event = DB::transaction(function () use ($actor, $data, $scope, $startsAt, $endsAt, $allDay): CalendarEvent {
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

            return $event;
        });

        return redirect()->route('calendar.index', [
            'view' => $this->preserveView($request),
            'date' => $startsAt->setTimezone($this->timezone())->toDateString(),
        ])->with('success', 'Calendar event created.');
    }

    public function update(Request $request, CalendarEvent $event): RedirectResponse
    {
        $data = $this->validated($request, allowConcurrencyToken: true);
        [$startsAt, $endsAt, $allDay] = $this->normalizeSchedule($data);

        DB::transaction(function () use ($request, $event, $data, $startsAt, $endsAt, $allDay): void {
            $locked = CalendarEvent::query()->lockForUpdate()->findOrFail($event->getKey());
            $actor = $this->access->authorizeMutation($request->user(), $locked);

            $expectedScope = match ($locked->scope) {
                'department' => 'office',
                'municipality' => 'municipality',
                default => 'personal',
            };
            abort_unless($data['scope'] === $expectedScope, 422, 'Calendar scope cannot be changed.');

            if (isset($data['expected_updated_at']) && $data['expected_updated_at'] !== '') {
                $currentUpdatedAt = $locked->updated_at?->toIso8601String();
                if ($currentUpdatedAt !== null && $currentUpdatedAt !== $data['expected_updated_at']) {
                    abort(409, 'This calendar event was updated by another session. Reload and try again.');
                }
            }

            $locked->update([
                'title' => trim($data['title']),
                'description' => isset($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null,
                'priority' => $data['priority'] ?? 'normal',
                'location' => isset($data['location']) && trim($data['location']) !== '' ? trim($data['location']) : null,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'all_day' => $allDay,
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
        $anchorDate = $event->starts_at
            ? CarbonImmutable::instance($event->starts_at)->setTimezone($this->timezone())->toDateString()
            : CarbonImmutable::now($this->timezone())->toDateString();

        DB::transaction(function () use ($request, $event): void {
            $locked = CalendarEvent::query()->lockForUpdate()->findOrFail($event->getKey());
            $actor = $this->access->authorizeMutation($request->user(), $locked);

            // Preserve the event record for auditability; never hard-delete.
            $locked->update([
                'status' => 'cancelled',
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

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $allowConcurrencyToken = false): array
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

        if ($allowConcurrencyToken) {
            $rules['expected_updated_at'] = ['nullable', 'string', 'max:64'];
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

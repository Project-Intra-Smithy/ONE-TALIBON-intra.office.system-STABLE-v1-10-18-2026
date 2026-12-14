<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Workflow\Authorization\TransactionActorEligibility;
use App\Models\CalendarEvent;
use App\Models\User;
use App\Models\WorkflowTransaction;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

final class CalendarWorkspaceQueryService
{
    public function __construct(
        private readonly TransactionVisibilityQuery $workRequests,
        private readonly TransactionActorEligibility $eligibility,
        private readonly CalendarManualEventAccess $manualAccess,
    ) {}

    private const VIEWS = ['month', 'week', 'day', 'schedule'];

    private const SCOPES = ['municipality', 'office', 'personal'];

    public function workspace(User $user, ?string $requestedView, ?string $requestedDate): array
    {
        $current = $this->eligibility->resolve($user);
        $timezone = (string) config('app.timezone', 'Asia/Manila');
        $now = CarbonImmutable::now($timezone);
        $view = in_array($requestedView, self::VIEWS, true) ? $requestedView : 'month';
        $anchor = $this->date($requestedDate, $timezone);
        [$rangeStart, $rangeEnd] = $this->range($view, $anchor);
        // Current office only: a cached Employee relation cannot confer access.
        $departmentId = $current['office_id'] ?? null;

        if ($current === null) {
            return [
                'events' => collect(),
                'calendar' => [
                    'view' => $view,
                    'anchor_date' => $anchor->toDateString(),
                    'today' => $now->toDateString(),
                    'range_start' => $rangeStart->toIso8601String(),
                    'range_end' => $rangeEnd->toIso8601String(),
                    'timezone' => $timezone,
                ],
            ];
        }

        $userId = (int) $current['user_id'];
        $authorityFlags = $this->manualAccess->activeAuthorityFlags($userId, (int) $departmentId);

        $events = $this->baseVisibleQuery($user, $userId, $departmentId)
            ->whereNull('archived_at')
            ->where('starts_at', '<=', $rangeEnd)
            ->where(function (Builder $query) use ($rangeStart): void {
                $query->where(function (Builder $openEnded) use ($rangeStart): void {
                    $openEnded->whereNull('ends_at')->where('starts_at', '>=', $rangeStart);
                })->orWhere('ends_at', '>=', $rangeStart);
            })
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->map(fn (CalendarEvent $event): array => $this->project($event, $current, $authorityFlags, $timezone, $now))
            ->values();

        return [
            'events' => $events,
            'calendar' => [
                'view' => $view,
                'anchor_date' => $anchor->toDateString(),
                'today' => $now->toDateString(),
                'range_start' => $rangeStart->toIso8601String(),
                'range_end' => $rangeEnd->toIso8601String(),
                'timezone' => $timezone,
            ],
        ];
    }

    /**
     * Paginated authorized History (non-archived past or cancelled events) or
     * Archive (explicitly archived manual events) sharing the exact same
     * scope-first visibility and source-authorization boundary.
     *
     * @param  array{search?:?string,from?:?string,to?:?string,scopes?:array<int,string>,page?:int}  $filters
     * @return array{
     *     items:list<array<string,mixed>>,
     *     pagination:array{current_page:int,last_page:int,per_page:int,total:int},
     *     counts:array{municipality:int,office:int,personal:int}
     * }
     */
    public function records(User $user, string $mode, array $filters = [], bool $includeItems = true): array
    {
        $empty = [
            'items' => [],
            'pagination' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 0],
            'counts' => ['municipality' => 0, 'office' => 0, 'personal' => 0],
        ];

        $current = $this->eligibility->resolve($user);
        if ($current === null) {
            return $empty;
        }

        $timezone = (string) config('app.timezone', 'Asia/Manila');
        $now = CarbonImmutable::now($timezone);
        $userId = (int) $current['user_id'];
        $departmentId = (int) $current['office_id'];
        $authorityFlags = $this->manualAccess->activeAuthorityFlags($userId, $departmentId);

        $query = $this->baseVisibleQuery($user, $userId, $departmentId);

        if ($mode === 'archive') {
            $query->whereNotNull('archived_at');
        } else {
            // History: non-archived past (by effective Manila end/start) or cancelled events.
            // Never auto-mutates event status to completed.
            $query->whereNull('archived_at')
                ->where(function (Builder $pastOrCancelled) use ($now): void {
                    $pastOrCancelled->where('status', 'cancelled')
                        ->orWhere(function (Builder $pastWithEnd) use ($now): void {
                            $pastWithEnd->whereNotNull('ends_at')->where('ends_at', '<', $now);
                        })
                        ->orWhere(function (Builder $pastWithoutEnd) use ($now): void {
                            $pastWithoutEnd->whereNull('ends_at')->where('starts_at', '<', $now);
                        });
                });
        }

        $search = isset($filters['search']) && is_string($filters['search']) ? trim($filters['search']) : '';
        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search)).'%';
            $query->where(function (Builder $searchQuery) use ($like): void {
                $searchQuery->whereRaw('LOWER(title) LIKE ?', [$like])
                    ->orWhereRaw("LOWER(COALESCE(location, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(description, '')) LIKE ?", [$like]);
            });
        }

        $fromDate = $this->parseDateOrNull($filters['from'] ?? null, $timezone);
        if ($fromDate !== null) {
            $fromStart = $fromDate->startOfDay();
            $query->where(function (Builder $q) use ($fromStart): void {
                $q->where(function (Builder $open) use ($fromStart): void {
                    $open->whereNull('ends_at')->where('starts_at', '>=', $fromStart);
                })->orWhere('ends_at', '>=', $fromStart);
            });
        }

        $toDate = $this->parseDateOrNull($filters['to'] ?? null, $timezone);
        if ($toDate !== null) {
            $query->where('starts_at', '<=', $toDate->endOfDay());
        }

        // Compute authorized per-bucket counts before scope filter narrows the page.
        $countRows = (clone $query)->get(['scope', 'source_domain', 'user_id', 'department_id']);
        $counts = ['municipality' => 0, 'office' => 0, 'personal' => 0];
        foreach ($countRows as $row) {
            $bucket = $this->resolveBucket($row, $userId, $departmentId);
            $counts[$bucket]++;
        }

        if (! $includeItems) {
            $total = $counts['municipality'] + $counts['office'] + $counts['personal'];

            return [
                'items' => [],
                'pagination' => ['current_page' => 1, 'last_page' => max(1, (int) ceil($total / 15)), 'per_page' => 15, 'total' => $total],
                'counts' => $counts,
            ];
        }

        $activeScopes = array_values(array_intersect(
            is_array($filters['scopes'] ?? null) ? $filters['scopes'] : self::SCOPES,
            self::SCOPES,
        ));
        if (count($activeScopes) === 0) {
            return [
                'items' => [],
                'pagination' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 0],
                'counts' => $counts,
            ];
        }
        if (count($activeScopes) < count(self::SCOPES)) {
            $query->where(function (Builder $bucketFilter) use ($activeScopes, $userId, $departmentId): void {
                if (in_array('personal', $activeScopes, true)) {
                    $bucketFilter->orWhere(function (Builder $p) use ($userId): void {
                        $p->where('scope', 'personal')
                            ->orWhere(function (Builder $src) use ($userId): void {
                                $src->where('source_domain', '<>', 'calendar_manual')
                                    ->where('user_id', $userId);
                            });
                    });
                }
                if (in_array('office', $activeScopes, true)) {
                    $bucketFilter->orWhere(function (Builder $o) use ($userId, $departmentId): void {
                        $o->where('scope', 'department')
                            ->where('department_id', $departmentId)
                            ->where(function (Builder $notOwnSrc) use ($userId): void {
                                $notOwnSrc->where('source_domain', 'calendar_manual')
                                    ->orWhereNull('user_id')
                                    ->orWhere('user_id', '<>', $userId);
                            });
                    });
                }
                if (in_array('municipality', $activeScopes, true)) {
                    $bucketFilter->orWhere(function (Builder $m) use ($userId): void {
                        $m->where('scope', 'municipality')
                            ->where(function (Builder $notOwnSrc) use ($userId): void {
                                $notOwnSrc->where('source_domain', 'calendar_manual')
                                    ->orWhereNull('user_id')
                                    ->orWhere('user_id', '<>', $userId);
                            });
                    });
                }
            });
        }

        if ($mode === 'archive') {
            $query->orderByDesc('archived_at')->orderByDesc('id');
        } else {
            $query->orderByDesc('starts_at')->orderByDesc('id');
        }

        $page = max(1, (int) ($filters['page'] ?? 1));
        $paginator = $query->paginate(15, ['*'], $mode.'_page', $page);

        $items = $paginator->getCollection()
            ->map(fn (CalendarEvent $event): array => $this->project($event, $current, $authorityFlags, $timezone, $now))
            ->values()
            ->all();

        return [
            'items' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'counts' => $counts,
        ];
    }

    private function baseVisibleQuery(User $user, int $userId, ?int $departmentId): Builder
    {
        return CalendarEvent::query()
            ->with('department:id,code,name,short_name')
            ->where(function (Builder $query) use ($userId, $departmentId): void {
                $query->where('scope', 'municipality')
                    ->orWhere(function (Builder $personal) use ($userId): void {
                        $personal->where('scope', 'personal')
                            ->where('user_id', $userId);
                    })
                    ->orWhere(function (Builder $sourcePersonal) use ($userId): void {
                        $sourcePersonal->where('source_domain', '<>', 'calendar_manual')
                            ->where('user_id', $userId);
                    });

                if ($departmentId) {
                    $query->orWhere(function (Builder $department) use ($departmentId): void {
                        $department->where('scope', 'department')
                            ->where('department_id', $departmentId);
                    });
                }
            })
            // Source-specific authorization still applies when a calendar
            // entry caches a Work Request title/URL. Other calendar domains
            // retain their existing independent scope and lifecycle.
            ->where(function (Builder $source) use ($user): void {
                $source->where(function (Builder $other): void {
                    $other->where(function (Builder $domain): void {
                        $domain->whereNull('source_domain')
                            ->orWhereNotIn('source_domain', ['transaction', 'work_request']);
                    })->where(function (Builder $type): void {
                        $type->whereNull('source_type')
                            ->orWhere('source_type', '<>', WorkflowTransaction::class);
                    })->where(function (Builder $url): void {
                        $url->whereNull('action_url')
                            ->orWhere('action_url', 'not like', '%/transactions/%');
                    });
                })->orWhere(function (Builder $transaction) use ($user): void {
                    $transaction->where('source_domain', 'transaction')
                        ->where('source_type', WorkflowTransaction::class)
                        ->whereIn('source_id', $this->workRequests->scope($user)->select('transactions.id'));
                });
            });
    }

    private function date(?string $value, string $timezone): CarbonImmutable
    {
        return $this->parseDateOrNull($value, $timezone) ?? CarbonImmutable::now($timezone)->startOfDay();
    }

    private function parseDateOrNull(mixed $value, string $timezone): ?CarbonImmutable
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            try {
                $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone);
                if ($date && $date->toDateString() === $value) {
                    return $date;
                }
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function range(string $view, CarbonImmutable $anchor): array
    {
        return match ($view) {
            'week' => [$anchor->startOfWeek(CarbonInterface::SUNDAY), $anchor->startOfWeek(CarbonInterface::SUNDAY)->addDays(6)->endOfDay()],
            'day' => [$anchor->startOfDay(), $anchor->endOfDay()],
            'schedule' => [$anchor->startOfDay(), $anchor->addDays(30)->endOfDay()],
            default => $this->monthRange($anchor),
        };
    }

    private function monthRange(CarbonImmutable $anchor): array
    {
        $start = $anchor->startOfMonth()->startOfWeek(CarbonInterface::SUNDAY);

        return [$start, $start->addDays(41)->endOfDay()];
    }

    private function resolveBucket(CalendarEvent $event, int $userId, ?int $departmentId): string
    {
        return $event->scope === 'personal' || ($event->source_domain !== 'calendar_manual' && (int) $event->user_id === $userId)
            ? 'personal'
            : ($event->scope === 'department' && $departmentId && (int) $event->department_id === $departmentId ? 'office' : 'municipality');
    }

    /**
     * @param  array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string}  $current
     * @param  array{department_manager:bool,municipality_publisher:bool}  $authorityFlags
     */
    private function project(CalendarEvent $event, array $current, array $authorityFlags, string $timezone, CarbonImmutable $now): array
    {
        $userId = $current['user_id'];
        $departmentId = $current['office_id'];
        $start = CarbonImmutable::instance($event->starts_at)->setTimezone($timezone);
        $end = $event->ends_at ? CarbonImmutable::instance($event->ends_at)->setTimezone($timezone) : null;
        $bucket = $this->resolveBucket($event, $userId, $departmentId);

        return [
            'id' => $event->id,
            'event_key' => $event->event_key,
            'event_type' => $event->event_type,
            'title' => $event->title,
            'description' => $event->description,
            'priority' => $event->priority,
            'starts_at' => $start->toIso8601String(),
            'ends_at' => $end?->toIso8601String(),
            'all_day' => (bool) $event->all_day,
            'start_date' => $start->toDateString(),
            'end_date' => $end?->toDateString(),
            'start_time' => $event->all_day ? null : $start->format('H:i'),
            'end_time' => $event->all_day || ! $end ? null : $end->format('H:i'),
            'location' => $event->location,
            'action_url' => $event->source_domain === 'transaction'
                && $event->source_type === WorkflowTransaction::class
                    ? '/transactions/'.$event->source_id
                    : $event->action_url,
            'status' => $event->status,
            'revision' => (int) ($event->revision ?? 1),
            'department' => $event->department ? [
                'code' => $event->department->code,
                'name' => $event->department->name,
                'short_name' => $event->department->short_name,
            ] : null,
            'calendar_bucket' => $bucket,
            'is_manual' => $this->manualAccess->isManualEvent($event),
            'is_past' => $this->manualAccess->isPastEvent($event, $now),
            'is_archived' => $event->archived_at !== null,
            'archived_at' => $event->archived_at?->setTimezone($timezone)->toIso8601String(),
            'cancelled_at' => $event->cancelled_at?->setTimezone($timezone)->toIso8601String(),
            'can_manage' => $this->manualAccess->canManageEvent($current, $event, $authorityFlags),
            'can_archive' => $this->manualAccess->canArchiveEvent($current, $event, $authorityFlags, $now),
            'can_restore' => $this->manualAccess->canRestoreEvent($current, $event, $authorityFlags),
            'updated_at' => $event->updated_at?->toIso8601String(),
        ];
    }
}

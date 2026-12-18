import CalendarMonthView from '../../components/calendar/CalendarMonthView';
import CalendarToolbar from '../../components/calendar/CalendarDateToolbar';
import CalendarEventDetails from '../../components/calendar/CalendarEventDetails';
import CalendarManualEventDialog from '../../components/calendar/CalendarManualEventDialog';
import CalendarAuthorityDialog from '../../components/calendar/CalendarAuthorityDialog';
import { Link, router, usePage } from '@inertiajs/react';
import {
    Archive,
    CalendarDays,
    ExternalLink,
    History,
    Plus,
    RotateCcw,
    Search,
    ShieldCheck,
} from 'lucide-react';
import { useState, useEffect, useMemo, type FormEvent } from 'react';
import { PageHeader } from '../../components/ui';
import { calendarAnchor } from '../../compat/uiContracts';
import { dateKey, monthDays } from '../../components/dashboard/schedulePresentation';
import AppLayout from '../../layouts/AppLayout';
import WorkspaceUnavailable from '../../components/WorkspaceUnavailable';
import type { CalendarBucket, CalendarFilters } from '../../components/calendar/calendarTypes';

export type CalendarEvent = {
    id: number;
    event_key: string;
    event_type: string;
    title: string;
    description?: string | null;
    priority: string;
    starts_at: string;
    ends_at?: string | null;
    all_day: boolean;
    location?: string | null;
    action_url?: string | null;
    status: string;
    revision?: number;
    department?: { code: string; name: string; short_name?: string | null } | null;
    calendar_bucket?: CalendarBucket;
    is_manual?: boolean;
    is_past?: boolean;
    is_archived?: boolean;
    archived_at?: string | null;
    cancelled_at?: string | null;
    can_manage?: boolean;
    can_archive?: boolean;
    can_restore?: boolean;
    updated_at?: string | null;
};

export type Calendar = {
    view: 'month' | 'week' | 'day' | 'schedule';
    anchor_date: string;
    today: string;
    range_start: string;
    range_end: string;
    timezone: string;
};

export type CalendarSection = 'calendar' | 'history' | 'archive';

export type CalendarPermissions = {
    enabled: boolean;
    personal: boolean;
    office: boolean;
    municipality: boolean;
    can_delegate_office: boolean;
    can_admin_global_assignments: boolean;
};

export type CalendarDelegationEntry = {
    id: number;
    user_id: number;
    name: string;
    position_title?: string | null;
    granted_at?: string | null;
    is_currently_eligible: boolean;
};

export type CalendarDelegationCandidate = {
    user_id: number;
    name: string;
    position_title?: string | null;
};

export type CalendarDelegations = {
    office_managers: CalendarDelegationEntry[];
    office_candidates: CalendarDelegationCandidate[];
};

export type CalendarGlobalPublisherEntry = {
    id: number;
    user_id: number;
    name: string;
    department?: string | null;
    position_title?: string | null;
    authorization_reference?: string | null;
    granted_at?: string | null;
    granted_by?: string | null;
    is_currently_eligible: boolean;
};

export type CalendarGlobalAssignment = {
    enabled: boolean;
    publishers: CalendarGlobalPublisherEntry[];
    candidates: Array<{ user_id: number; name: string; department?: string | null; position_title?: string | null }>;
};

export type CalendarRecordSet = {
    items: CalendarEvent[];
    pagination: { current_page: number; last_page: number; per_page: number; total: number };
    counts: Record<CalendarBucket, number>;
};

export type CalendarRecordFilters = {
    search: string;
    from: string;
    to: string;
    scopes: CalendarBucket[];
};

const defaultPermissions: CalendarPermissions = {
    enabled: false,
    personal: false,
    office: false,
    municipality: false,
    can_delegate_office: false,
    can_admin_global_assignments: false,
};

const defaultDelegations: CalendarDelegations = {
    office_managers: [],
    office_candidates: [],
};

const emptyRecordSet: CalendarRecordSet = {
    items: [],
    pagination: { current_page: 1, last_page: 1, per_page: 15, total: 0 },
    counts: { municipality: 0, office: 0, personal: 0 },
};

const defaultRecordFilters: CalendarRecordFilters = {
    search: '',
    from: '',
    to: '',
    scopes: ['municipality', 'office', 'personal'],
};

const calendarFilterMeta: { key: CalendarBucket; label: string; accent: string; chipTone: string }[] = [
    { key: 'personal', label: 'Personal', accent: 'accent-amber-700', chipTone: 'border-amber-300 bg-amber-50/75 text-amber-950 dark:border-amber-800 dark:bg-amber-950/35 dark:text-amber-200' },
    { key: 'office', label: 'My Office', accent: 'accent-sky-700', chipTone: 'border-sky-300 bg-sky-50/75 text-sky-950 dark:border-sky-800 dark:bg-sky-950/35 dark:text-sky-200' },
    { key: 'municipality', label: 'Municipal', accent: 'accent-[#145a43]', chipTone: 'border-emerald-300 bg-emerald-50/75 text-emerald-950 dark:border-emerald-800 dark:bg-emerald-950/35 dark:text-emerald-200' },
];

const formatDate = (value: string, timezone?: string) =>
    Number.isNaN(Date.parse(value))
        ? 'Date unavailable'
        : new Date(value).toLocaleString([], {
              timeZone: timezone,
              month: 'short',
              day: 'numeric',
              year: 'numeric',
              hour: 'numeric',
              minute: '2-digit',
          });

const formatTimeOnly = (value: string, timezone?: string) =>
    Number.isNaN(Date.parse(value))
        ? ''
        : new Date(value).toLocaleTimeString([], {
              timeZone: timezone,
              hour: 'numeric',
              minute: '2-digit',
          });

const humanize = (value: string) =>
    value.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());

const bucketLabel = (bucket?: CalendarBucket) => {
    if (bucket === 'personal') return 'Personal';
    if (bucket === 'office') return 'My Office';
    return 'Municipal';
};

const dateOnly = (value: string, timezone: string) => dateKey(value, timezone);

const dateSequence = (start: string, end: string) => {
    const dates: string[] = [];
    const cursor = new Date(`${start}T00:00:00Z`);
    const last = new Date(`${end}T00:00:00Z`);

    while (!Number.isNaN(cursor.getTime()) && cursor <= last && dates.length < 42) {
        dates.push(cursor.toISOString().slice(0, 10));
        cursor.setUTCDate(cursor.getUTCDate() + 1);
    }

    return dates;
};

const eventOccursOn = (event: CalendarEvent, day: string, timezone: string) => {
    const start = dateOnly(event.starts_at, timezone);
    const end = dateOnly(event.ends_at ?? event.starts_at, timezone);
    return Boolean(start && end && start <= day && end >= day);
};

const dateHeading = (day: string, options: Intl.DateTimeFormatOptions) =>
    new Date(`${day}T00:00:00Z`).toLocaleDateString('en-US', { ...options, timeZone: 'UTC' });

function EventButton({
    event,
    timezone,
    onOpen,
    chipClass,
    compact = false,
}: {
    event: CalendarEvent;
    timezone: string;
    onOpen: (event: CalendarEvent) => void;
    chipClass: string;
    compact?: boolean;
}) {
    const isCancelled = event.status === 'cancelled';
    return (
        <div
            data-event-status={event.status}
            className={`aj-calendar-event rounded-lg border px-3 py-2 ${
                isCancelled
                    ? 'border-rose-300 bg-rose-50/75 text-rose-900/80 dark:border-rose-900 dark:bg-rose-950/35 dark:text-rose-200/80'
                    : chipClass
            }`}
        >
            <button
                type="button"
                onClick={() => onOpen(event)}
                className="w-full text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-700"
                aria-label={`Open ${isCancelled ? 'cancelled ' : ''}${event.title} details`}
            >
                <span className="flex flex-wrap items-center gap-1.5">
                    {isCancelled && (
                        <span className="rounded bg-rose-200 px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wide text-rose-900 dark:bg-rose-900 dark:text-rose-100">
                            Cancelled
                        </span>
                    )}
                    <span className={`${compact ? 'text-xs' : 'text-sm'} font-bold ${isCancelled ? 'line-through opacity-80' : ''}`}>
                        {event.title}
                    </span>
                </span>
                <span className="mt-0.5 block text-xs opacity-80">
                    {event.all_day ? 'All day' : formatTimeOnly(event.starts_at, timezone)}
                    {event.location ? ` • ${event.location}` : ''}
                </span>
            </button>
            {event.action_url && !compact && (
                <Link
                    href={event.action_url}
                    className="mt-2 inline-flex min-h-[36px] items-center gap-1 text-xs font-bold underline decoration-transparent underline-offset-2 hover:decoration-current focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-700"
                >
                    Open <ExternalLink size={13} aria-hidden="true" />
                </Link>
            )}
        </div>
    );
}

export default function CalendarIndex({
    events,
    calendar,
    section = 'calendar',
    recordFilters,
    historyRecords,
    archiveRecords,
    calendarPermissions,
    calendarDelegations,
    calendarGlobalAssignment,
}: {
    events: CalendarEvent[];
    calendar: Calendar;
    section?: CalendarSection;
    recordFilters?: CalendarRecordFilters;
    historyRecords?: CalendarRecordSet;
    archiveRecords?: CalendarRecordSet;
    calendarPermissions?: CalendarPermissions;
    calendarDelegations?: CalendarDelegations;
    calendarGlobalAssignment?: CalendarGlobalAssignment | null;
}) {
    if (!Array.isArray(events) || !calendar) return <WorkspaceUnavailable title="Calendar" />;

    return (
        <CalendarWorkspace
            events={events}
            calendar={calendar}
            section={section}
            recordFilters={recordFilters ?? defaultRecordFilters}
            historyRecords={historyRecords ?? emptyRecordSet}
            archiveRecords={archiveRecords ?? emptyRecordSet}
            permissions={calendarPermissions ?? defaultPermissions}
            delegations={calendarDelegations ?? defaultDelegations}
            globalAssignment={calendarGlobalAssignment ?? null}
        />
    );
}

function CalendarWorkspace({
    events,
    calendar,
    section,
    recordFilters,
    historyRecords,
    archiveRecords,
    permissions,
    delegations,
    globalAssignment,
}: {
    events: CalendarEvent[];
    calendar: Calendar;
    section: CalendarSection;
    recordFilters: CalendarRecordFilters;
    historyRecords: CalendarRecordSet;
    archiveRecords: CalendarRecordSet;
    permissions: CalendarPermissions;
    delegations: CalendarDelegations;
    globalAssignment: CalendarGlobalAssignment | null;
}) {
    const page = usePage<{ flash?: { success?: string | null; error?: string | null } }>();
    const flashStatus = page.props.flash?.success ?? null;
    const view = ['month', 'week', 'day', 'schedule'].includes(calendar?.view)
        ? calendar.view
        : 'month';
    const timezone = calendar?.timezone || 'Asia/Manila';
    const anchor = calendarAnchor(calendar?.anchor_date, calendar?.today) ?? calendar?.today ?? new Date().toISOString().slice(0, 10);
    const today = calendar?.today ?? new Date().toISOString().slice(0, 10);
    const safeEvents = Array.isArray(events) ? events : [];

    const [selectedDate, setSelectedDate] = useState<string>(anchor);
    const [activeEvent, setActiveEvent] = useState<CalendarEvent | null>(null);
    const [filters, setFilters] = useState<CalendarFilters>({
        municipality: recordFilters.scopes.includes('municipality'),
        office: recordFilters.scopes.includes('office'),
        personal: recordFilters.scopes.includes('personal'),
    });
    const [searchText, setSearchText] = useState(recordFilters.search);
    const [fromDate, setFromDate] = useState(recordFilters.from);
    const [toDate, setToDate] = useState(recordFilters.to);
    const [editorOpen, setEditorOpen] = useState(false);
    const [editingEvent, setEditingEvent] = useState<CalendarEvent | null>(null);
    const [authorityOpen, setAuthorityOpen] = useState(false);
    const [mutating, setMutating] = useState(false);
    const [lifecycleConflict, setLifecycleConflict] = useState<string | null>(null);

    useEffect(() => {
        setSelectedDate(anchor);
    }, [anchor]);

    useEffect(() => {
        setFilters({
            municipality: recordFilters.scopes.includes('municipality'),
            office: recordFilters.scopes.includes('office'),
            personal: recordFilters.scopes.includes('personal'),
        });
    }, [recordFilters.scopes.join(',')]);

    useEffect(() => {
        setSearchText(recordFilters.search);
        setFromDate(recordFilters.from);
        setToDate(recordFilters.to);
    }, [recordFilters.search, recordFilters.from, recordFilters.to]);

    useEffect(() => {
        if (!activeEvent) return;
        const pool = [...safeEvents, ...historyRecords.items, ...archiveRecords.items];
        const fresh = pool.find((item) => item.id === activeEvent.id);
        if (fresh) {
            if (fresh.revision !== activeEvent.revision || fresh.status !== activeEvent.status || fresh.archived_at !== activeEvent.archived_at) {
                setActiveEvent(fresh);
            }
        }
    }, [safeEvents, historyRecords.items, archiveRecords.items]);

    const canCreateAny = permissions.enabled && (permissions.personal || permissions.office || permissions.municipality);
    const canDelegateOffice = permissions.enabled && permissions.can_delegate_office;

    const bucketCounts = useMemo(() => {
        if (section === 'history') return historyRecords.counts;
        if (section === 'archive') return archiveRecords.counts;
        const counts: Record<CalendarBucket, number> = { municipality: 0, office: 0, personal: 0 };
        for (const event of safeEvents) {
            const bucket: CalendarBucket = event.calendar_bucket ?? 'municipality';
            counts[bucket] = (counts[bucket] ?? 0) + 1;
        }
        return counts;
    }, [section, safeEvents, historyRecords.counts, archiveRecords.counts]);

    const filteredEvents = useMemo(
        () => safeEvents.filter((event) => filters[event.calendar_bucket ?? 'municipality'] !== false),
        [safeEvents, filters],
    );

    const buildQuery = (overrides: Record<string, string | number | undefined>) => {
        const activeScopes = (['municipality', 'office', 'personal'] as const).filter((k) => filters[k]);
        const targetSection = String(overrides.section ?? section);
        const params: Record<string, string> = {};
        if (targetSection !== 'calendar') {
            params.section = targetSection;
        }
        params.view = String(overrides.view ?? view);
        params.date = String(overrides.date ?? selectedDate);
        const scopesVal =
            overrides.scopes !== undefined
                ? String(overrides.scopes)
                : activeScopes.length === 0
                  ? 'none'
                  : activeScopes.join(',');
        if (scopesVal !== 'municipality,office,personal') {
            params.scopes = scopesVal;
        }
        const s = overrides.search !== undefined ? String(overrides.search) : searchText;
        const f = overrides.from !== undefined ? String(overrides.from) : fromDate;
        const t = overrides.to !== undefined ? String(overrides.to) : toDate;
        if (s.trim()) params.search = s.trim();
        if (f) params.from = f;
        if (t) params.to = t;
        if (overrides.history_page) params.history_page = String(overrides.history_page);
        if (overrides.archive_page) params.archive_page = String(overrides.archive_page);
        return params;
    };

    const navigateSection = (nextSection: CalendarSection) => {
        setLifecycleConflict(null);
        router.get('/calendar', buildQuery({ section: nextSection, history_page: undefined, archive_page: undefined }), {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const toggleFilter = (bucket: CalendarBucket) => {
        const next = { ...filters, [bucket]: !filters[bucket] };
        setFilters(next);
        if (section !== 'calendar') {
            const activeScopes = (['municipality', 'office', 'personal'] as const).filter((k) => next[k]);
            router.get(
                '/calendar',
                buildQuery({
                    scopes: activeScopes.length === 0 ? 'none' : activeScopes.join(','),
                    history_page: 1,
                    archive_page: 1,
                }),
                { preserveState: true, preserveScroll: true, replace: true },
            );
        }
    };

    const applyRecordSearch = (e: FormEvent) => {
        e.preventDefault();
        router.get('/calendar', buildQuery({ search: searchText, from: fromDate, to: toDate, history_page: 1, archive_page: 1 }), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const clearRecordFilters = () => {
        setSearchText('');
        setFromDate('');
        setToDate('');
        setFilters({ municipality: true, office: true, personal: true });
        router.get('/calendar', { section, view, date: selectedDate }, { preserveState: true, preserveScroll: true, replace: true });
    };

    const navigateTo = (newView: string, newDate: string) => {
        router.get('/calendar', buildQuery({ view: newView, date: newDate }), {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const navigatePeriod = (direction: -1 | 1) => {
        const currentDate = new Date(`${selectedDate}T00:00:00Z`);
        if (Number.isNaN(currentDate.getTime())) return;

        if (view === 'month') {
            currentDate.setUTCDate(1);
            currentDate.setUTCMonth(currentDate.getUTCMonth() + direction);
        } else if (view === 'schedule') {
            currentDate.setUTCDate(currentDate.getUTCDate() + direction * 31);
        } else if (view === 'week') {
            currentDate.setUTCDate(currentDate.getUTCDate() + direction * 7);
        } else if (view === 'day') {
            currentDate.setUTCDate(currentDate.getUTCDate() + direction);
        }

        const nextDateStr = currentDate.toISOString().slice(0, 10);
        setSelectedDate(nextDateStr);
        navigateTo(view, nextDateStr);
    };

    const openCreateDialog = () => {
        setEditingEvent(null);
        setEditorOpen(true);
    };

    const openEditDialog = (event: CalendarEvent) => {
        setActiveEvent(null);
        setEditingEvent(event);
        setEditorOpen(true);
    };

    const handleLifecycleError = (errors: Record<string, string>) => {
        const message = errors.conflict || Object.values(errors)[0];
        if (message) {
            setLifecycleConflict(String(message));
        }
    };

    const reloadLatestCalendar = () => {
        setLifecycleConflict(null);
        router.reload({
            onSuccess: () => {
                setActiveEvent(null);
            },
        });
    };

    const handleCancelEvent = (event: CalendarEvent) => {
        setLifecycleConflict(null);
        setMutating(true);
        router.delete(`/calendar/events/${event.id}`, {
            data: { view, revision: event.revision ?? 1 },
            preserveScroll: true,
            onSuccess: () => {
                setMutating(false);
                setLifecycleConflict(null);
                setActiveEvent(null);
            },
            onError: handleLifecycleError,
            onFinish: () => setMutating(false),
        });
    };

    const handleArchiveEvent = (event: CalendarEvent) => {
        setLifecycleConflict(null);
        setMutating(true);
        router.post(
            `/calendar/events/${event.id}/archive`,
            { revision: event.revision ?? 1, section },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setMutating(false);
                    setLifecycleConflict(null);
                    setActiveEvent(null);
                },
                onError: handleLifecycleError,
                onFinish: () => setMutating(false),
            },
        );
    };

    const handleRestoreEvent = (event: CalendarEvent) => {
        setLifecycleConflict(null);
        setMutating(true);
        router.post(
            `/calendar/events/${event.id}/restore`,
            { revision: event.revision ?? 1, section },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setMutating(false);
                    setLifecycleConflict(null);
                    setActiveEvent(null);
                },
                onError: handleLifecycleError,
                onFinish: () => setMutating(false),
            },
        );
    };

    const daysInMonth = monthDays(selectedDate);
    const monthTitle = daysInMonth.length
        ? new Date(`${daysInMonth[0]}T00:00:00Z`).toLocaleDateString('en-US', {
              month: 'long',
              year: 'numeric',
              timeZone: 'UTC',
          })
        : 'Calendar';

    const rangeStart = dateOnly(calendar.range_start, timezone) ?? anchor;
    const rangeEnd = dateOnly(calendar.range_end, timezone) ?? anchor;
    const rangeDays = dateSequence(rangeStart, rangeEnd);
    const periodTitle = view === 'month'
        ? monthTitle
        : view === 'day'
          ? dateHeading(anchor, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })
          : `${dateHeading(rangeStart, { month: 'short', day: 'numeric', year: 'numeric' })} – ${dateHeading(rangeEnd, { month: 'short', day: 'numeric', year: 'numeric' })}`;
    const periodName = view === 'month' ? 'calendar month' : view === 'schedule' ? 'schedule window' : view;

    const selectedDayEvents = useMemo(
        () => filteredEvents.filter((event) => eventOccursOn(event, selectedDate, timezone)),
        [filteredEvents, selectedDate, timezone],
    );

    const getPriorityBadgeClass = (priority: string) => {
        switch (priority) {
            case 'urgent':
                return 'bg-rose-100 text-rose-900 border-rose-300 dark:bg-rose-950/60 dark:text-rose-200';
            case 'high':
                return 'bg-amber-100 text-amber-900 border-amber-300 dark:bg-amber-950/60 dark:text-amber-200';
            default:
                return 'bg-emerald-100 text-emerald-900 border-emerald-300 dark:bg-emerald-950/60 dark:text-emerald-200';
        }
    };

    const getEventChipClass = (bucket?: CalendarBucket) => {
        switch (bucket) {
            case 'personal':
                return 'bg-amber-50 text-amber-950 border-amber-200 hover:bg-amber-100 dark:bg-amber-950/40 dark:text-amber-200 dark:border-amber-800';
            case 'office':
                return 'bg-sky-50 text-sky-950 border-sky-200 hover:bg-sky-100 dark:bg-sky-950/40 dark:text-sky-200 dark:border-sky-800';
            default:
                return 'bg-emerald-50 text-[#145a43] border-emerald-200 hover:bg-emerald-100 dark:bg-emerald-950/40 dark:text-emerald-200 dark:border-emerald-800';
        }
    };

    const canManageAccess = canDelegateOffice || (permissions.enabled && permissions.can_admin_global_assignments);
    const activeRecordSet = section === 'archive' ? archiveRecords : historyRecords;
    const historyTotal = historyRecords.counts.municipality + historyRecords.counts.office + historyRecords.counts.personal;
    const archiveTotal = archiveRecords.counts.municipality + archiveRecords.counts.office + archiveRecords.counts.personal;

    const headerTitle =
        section === 'history'
            ? 'Past & Cancelled Events'
            : section === 'archive'
                ? 'Archived Calendar Events'
                : 'Schedule & Deadlines';
    const headerSubtitle =
        section === 'history'
            ? 'Review past or cancelled events across your Personal, My Office, and Municipal calendars.'
            : section === 'archive'
                ? 'Archived manual events kept out of the active calendar. Authorized managers can restore them anytime.'
                : 'View and schedule Personal, My Office, and Municipal events alongside Work Request deadlines.';

    return (
        <AppLayout workspaceRefinement title="Calendar">
            <div className="aj-calendar mx-auto max-w-[1440px] space-y-4 px-4 py-5 sm:px-6">
                <PageHeader
                    eyebrow="Calendar"
                    title={headerTitle}
                    subtitle={headerSubtitle}
                    actions={
                        <div className="flex flex-wrap items-center gap-2">
                            {canCreateAny && (
                                <button
                                    type="button"
                                    onClick={openCreateDialog}
                                    className="municipal-primary-button"
                                >
                                    <Plus size={16} aria-hidden="true" />
                                    <span>New Event</span>
                                </button>
                            )}
                            {canManageAccess && (
                                <button
                                    type="button"
                                    onClick={() => setAuthorityOpen(true)}
                                    className="municipal-secondary-button"
                                >
                                    <ShieldCheck size={15} aria-hidden="true" />
                                    <span>Manage Access</span>
                                </button>
                            )}
                        </div>
                    }
                />

                {flashStatus && (
                    <div
                        role="status"
                        className="rounded-xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-950 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200"
                    >
                        {flashStatus}
                    </div>
                )}

                {lifecycleConflict && !activeEvent && (
                    <div
                        role="alert"
                        data-conflict-banner="true"
                        className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-950 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200"
                    >
                        <span>{lifecycleConflict}</span>
                        <button
                            type="button"
                            onClick={reloadLatestCalendar}
                            className="inline-flex min-h-[38px] items-center rounded-lg border border-amber-400 bg-white px-3 py-1.5 text-xs font-bold text-amber-950 hover:bg-amber-100 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100"
                        >
                            Reload Latest
                        </button>
                    </div>
                )}

                {/* Compact Scheduling Bar: View Switcher + Scope Chips + Secondary History/Archive Controls */}
                <section aria-label="Calendar controls and filters" className="tcds-card space-y-3 p-3.5 sm:p-4">
                    <div className="flex flex-wrap items-center justify-between gap-2.5">
                        {section === 'calendar' ? (
                            <nav aria-label="Calendar views" className="inline-flex flex-wrap rounded-lg border border-[var(--border-default)] bg-[var(--surface-recessed)] p-1">
                                {(['month', 'week', 'day', 'schedule'] as const).map((option) => (
                                    <button
                                        key={option}
                                        type="button"
                                        onClick={() => navigateTo(option, anchor)}
                                        aria-current={view === option ? 'page' : undefined}
                                        className={`inline-flex min-h-10 items-center rounded-md px-3.5 text-sm font-semibold capitalize transition-colors ${
                                            view === option
                                                ? 'bg-[var(--brand-primary)] text-white shadow-sm'
                                                : 'text-[var(--ink-secondary)] hover:text-[var(--ink-primary)]'
                                        }`}
                                    >
                                        {option}
                                    </button>
                                ))}
                            </nav>
                        ) : (
                            <button
                                type="button"
                                onClick={() => navigateSection('calendar')}
                                className="municipal-secondary-button"
                            >
                                <CalendarDays size={15} aria-hidden="true" />
                                <span>Back to Calendar</span>
                            </button>
                        )}

                        {/* Secondary contextual controls for History & Archive */}
                        <nav aria-label="Calendar records" className="flex flex-wrap items-center gap-1.5">
                            <button
                                type="button"
                                onClick={() => (section === 'history' ? navigateSection('calendar') : navigateSection('history'))}
                                aria-current={section === 'history' ? 'page' : undefined}
                                className={`inline-flex min-h-10 items-center gap-1.5 rounded-lg border px-3 text-xs font-semibold transition-colors ${
                                    section === 'history'
                                        ? 'border-[var(--brand-primary)] bg-[var(--brand-soft)] text-[var(--brand-ink)]'
                                        : 'border-[var(--border-default)] bg-[var(--surface-card)] text-[var(--ink-secondary)] hover:bg-[var(--surface-hover)] hover:text-[var(--ink-primary)]'
                                }`}
                            >
                                <History size={14} aria-hidden="true" />
                                <span>History</span>
                                <span className="rounded-full bg-[var(--surface-recessed)] px-1.5 py-0.5 text-[11px] font-bold">
                                    {historyTotal}
                                </span>
                            </button>
                            <button
                                type="button"
                                onClick={() => (section === 'archive' ? navigateSection('calendar') : navigateSection('archive'))}
                                aria-current={section === 'archive' ? 'page' : undefined}
                                className={`inline-flex min-h-10 items-center gap-1.5 rounded-lg border px-3 text-xs font-semibold transition-colors ${
                                    section === 'archive'
                                        ? 'border-[var(--brand-primary)] bg-[var(--brand-soft)] text-[var(--brand-ink)]'
                                        : 'border-[var(--border-default)] bg-[var(--surface-card)] text-[var(--ink-secondary)] hover:bg-[var(--surface-hover)] hover:text-[var(--ink-primary)]'
                                }`}
                            >
                                <Archive size={14} aria-hidden="true" />
                                <span>Archive</span>
                                <span className="rounded-full bg-[var(--surface-recessed)] px-1.5 py-0.5 text-[11px] font-bold">
                                    {archiveTotal}
                                </span>
                            </button>
                        </nav>
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-2.5 border-t border-[var(--border-default)] pt-3">
                        <fieldset className="flex flex-wrap items-center gap-2">
                            <legend className="sr-only">Filter calendars</legend>
                            {calendarFilterMeta.map((item) => (
                                <label
                                    key={item.key}
                                    className={`inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-lg border px-3 py-1.5 text-xs font-semibold transition-colors sm:text-sm ${
                                        filters[item.key]
                                            ? item.chipTone
                                            : 'border-[var(--border-default)] bg-[var(--surface-card)] text-[var(--ink-secondary)] opacity-75 hover:opacity-100'
                                    }`}
                                >
                                    <input
                                        type="checkbox"
                                        checked={filters[item.key]}
                                        onChange={() => toggleFilter(item.key)}
                                        className={`h-4 w-4 rounded ${item.accent}`}
                                    />
                                    <span>{item.label}</span>
                                    <span className="rounded-full bg-black/10 px-1.5 py-0.5 text-[11px] font-bold">
                                        {bucketCounts[item.key]}
                                    </span>
                                </label>
                            ))}
                            {(!filters.municipality || !filters.office || !filters.personal) && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setFilters({ municipality: true, office: true, personal: true });
                                        if (section !== 'calendar') {
                                            router.get('/calendar', buildQuery({ scopes: 'municipality,office,personal', history_page: 1, archive_page: 1 }), {
                                                preserveState: true,
                                                preserveScroll: true,
                                                replace: true,
                                            });
                                        }
                                    }}
                                    className="min-h-10 px-2 text-xs font-bold text-[var(--brand-ink)] underline underline-offset-2"
                                >
                                    Show all
                                </button>
                            )}
                        </fieldset>

                        <span className="text-xs font-medium text-[var(--ink-secondary)]">
                            {section === 'calendar'
                                ? `${filteredEvents.length} event${filteredEvents.length === 1 ? '' : 's'} shown · ${timezone}`
                                : `${activeRecordSet.pagination.total} record${activeRecordSet.pagination.total === 1 ? '' : 's'}`}
                        </span>
                    </div>

                    {section !== 'calendar' && (
                        <form onSubmit={applyRecordSearch} aria-label="Search and filter calendar records" className="grid gap-3 border-t border-[var(--border-default)] pt-3 sm:grid-cols-2 lg:grid-cols-5">
                            <label className="text-xs font-semibold text-[var(--ink-secondary)] lg:col-span-2">
                                Search title, location, or notes
                                <div className="relative mt-1">
                                    <Search size={14} aria-hidden="true" className="pointer-events-none absolute left-3 top-3.5 text-slate-400" />
                                    <input
                                        type="search"
                                        value={searchText}
                                        onChange={(e) => setSearchText(e.target.value)}
                                        placeholder="Search calendar records…"
                                        className="tcds-input pl-9"
                                    />
                                </div>
                            </label>
                            <label className="text-xs font-semibold text-[var(--ink-secondary)]">
                                From date
                                <input
                                    type="date"
                                    value={fromDate}
                                    onChange={(e) => setFromDate(e.target.value)}
                                    className="tcds-input mt-1"
                                />
                            </label>
                            <label className="text-xs font-semibold text-[var(--ink-secondary)]">
                                To date
                                <input
                                    type="date"
                                    value={toDate}
                                    onChange={(e) => setToDate(e.target.value)}
                                    className="tcds-input mt-1"
                                />
                            </label>
                            <div className="flex items-end gap-2">
                                <button type="submit" className="municipal-primary-button flex-1">
                                    Apply
                                </button>
                                {(searchText || fromDate || toDate) && (
                                    <button
                                        type="button"
                                        onClick={clearRecordFilters}
                                        className="municipal-secondary-button"
                                    >
                                        Clear
                                    </button>
                                )}
                            </div>
                        </form>
                    )}
                </section>

                {section === 'calendar' ? (
                    <div className={view === 'month' ? 'grid gap-4 xl:grid-cols-[minmax(0,1fr)_340px] xl:items-start' : 'space-y-4'}>
                        {/* Calendar Workspace (Month / Week / Day / Schedule) */}
                        <div className="min-w-0 rounded-xl border border-[var(--border-default)] bg-[var(--surface-card)] shadow-sm">
                            <CalendarToolbar
                                view={periodName}
                                title={periodTitle}
                                date={selectedDate}
                                onDate={(date) => {
                                    setSelectedDate(date);
                                    navigateTo(view, date);
                                }}
                                onToday={() => {
                                    setSelectedDate(today);
                                    navigateTo(view, today);
                                }}
                                onPrevious={() => navigatePeriod(-1)}
                                onNext={() => navigatePeriod(1)}
                            />

                            {view === 'month' && (
                                <CalendarMonthView
                                    events={filteredEvents}
                                    calendar={calendar}
                                    anchor={selectedDate}
                                    selectedDay={selectedDate}
                                    onSelectDay={setSelectedDate}
                                    onSelectEvent={setActiveEvent}
                                    onNavigate={navigateTo}
                                />
                            )}

                            {view === 'week' && (
                                <section aria-label={`Week of ${rangeStart}`} data-calendar-view="week" className="overflow-x-auto p-3 sm:p-5">
                                    <div className="grid min-w-[760px] grid-cols-7 divide-x divide-slate-200 rounded-xl border border-slate-200 dark:divide-slate-700 dark:border-slate-700">
                                        {rangeDays.map((day) => {
                                            const dayEvents = filteredEvents.filter((event) => eventOccursOn(event, day, timezone));
                                            const allDay = dayEvents.filter((event) => event.all_day);
                                            const timed = dayEvents.filter((event) => !event.all_day);
                                            return (
                                                <section key={day} aria-label={`${day}, ${dayEvents.length} events`} className={day === today ? 'bg-emerald-50/60 dark:bg-emerald-950/20' : ''}>
                                                    <button type="button" onClick={() => navigateTo('day', day)} className="min-h-[64px] w-full border-b border-slate-200 px-2 py-3 text-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-emerald-700 dark:border-slate-700">
                                                        <span className="block text-xs font-bold uppercase text-slate-500">{dateHeading(day, { weekday: 'short' })}</span>
                                                        <span className="mt-1 block text-lg font-extrabold text-slate-900 dark:text-white">{dateHeading(day, { day: 'numeric' })}</span>
                                                    </button>
                                                    <div className="min-h-[260px] space-y-3 p-2">
                                                        {allDay.length > 0 && (
                                                            <div aria-label="All-day events" className="space-y-1 border-b border-slate-200 pb-2 dark:border-slate-700">
                                                                {allDay.map((event) => (
                                                                    <EventButton key={event.id} event={event} timezone={timezone} compact onOpen={setActiveEvent} chipClass={getEventChipClass(event.calendar_bucket)} />
                                                                ))}
                                                            </div>
                                                        )}
                                                        <div aria-label="Timed events" className="space-y-1.5">
                                                            {timed.map((event) => (
                                                                <EventButton key={event.id} event={event} timezone={timezone} compact onOpen={setActiveEvent} chipClass={getEventChipClass(event.calendar_bucket)} />
                                                            ))}
                                                        </div>
                                                        {dayEvents.length === 0 && <p className="py-5 text-center text-xs text-slate-400">No events</p>}
                                                    </div>
                                                </section>
                                            );
                                        })}
                                    </div>
                                </section>
                            )}

                            {view === 'day' && (
                                <section aria-label={`Day agenda for ${anchor}`} data-calendar-view="day" className="p-4 sm:p-6">
                                    {(() => {
                                        const dayEvents = filteredEvents.filter((event) => eventOccursOn(event, anchor, timezone));
                                        const allDay = dayEvents.filter((event) => event.all_day);
                                        const timed = dayEvents.filter((event) => !event.all_day);
                                        return (
                                            <div className="space-y-5">
                                                <div>
                                                    <h3 className="text-xs font-bold uppercase tracking-wider text-slate-500">All-day events</h3>
                                                    <div className="mt-2 space-y-2">
                                                        {allDay.length ? allDay.map((event) => <EventButton key={event.id} event={event} timezone={timezone} onOpen={setActiveEvent} chipClass={getEventChipClass(event.calendar_bucket)} />) : <p className="text-sm text-slate-500">No all-day events.</p>}
                                                    </div>
                                                </div>
                                                <div>
                                                    <h3 className="text-xs font-bold uppercase tracking-wider text-slate-500">Timed agenda</h3>
                                                    <div className="mt-2 divide-y divide-slate-200 border-y border-slate-200 dark:divide-slate-700 dark:border-slate-700">
                                                        {timed.length ? timed.map((event) => (
                                                            <div key={event.id} className="grid grid-cols-[6rem_1fr] gap-3 py-3 sm:grid-cols-[8rem_1fr]">
                                                                <time className="text-sm font-bold text-[#145a43] dark:text-emerald-300">{formatTimeOnly(event.starts_at, timezone)}</time>
                                                                <EventButton event={event} timezone={timezone} onOpen={setActiveEvent} chipClass={getEventChipClass(event.calendar_bucket)} />
                                                            </div>
                                                        )) : <p className="py-6 text-center text-sm text-slate-500">No timed events.</p>}
                                                    </div>
                                                </div>
                                            </div>
                                        );
                                    })()}
                                </section>
                            )}

                            {view === 'schedule' && (
                                <section aria-label={`${rangeStart} through ${rangeEnd} schedule`} data-calendar-view="schedule" className="p-4 sm:p-6">
                                    <div className="space-y-6">
                                        {rangeDays
                                            .filter((day) => filteredEvents.some((event) => eventOccursOn(event, day, timezone)))
                                            .map((day) => {
                                                const dayEvents = filteredEvents.filter((event) => eventOccursOn(event, day, timezone));
                                                return (
                                                    <section key={day} aria-labelledby={`schedule-${day}`} className="grid gap-3 sm:grid-cols-[11rem_1fr]">
                                                        <h3 id={`schedule-${day}`} className="text-sm font-extrabold text-slate-900 dark:text-white">
                                                            {dateHeading(day, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' })}
                                                        </h3>
                                                        <div className="space-y-2">
                                                            {dayEvents.map((event) => (
                                                                <EventButton key={event.id} event={event} timezone={timezone} onOpen={setActiveEvent} chipClass={getEventChipClass(event.calendar_bucket)} />
                                                            ))}
                                                        </div>
                                                    </section>
                                                );
                                            })}
                                        {!filteredEvents.length && <p className="py-8 text-center text-base text-slate-500">No calendar events are visible in this 31-day schedule.</p>}
                                    </div>
                                </section>
                            )}
                        </div>

                        {/* Single Unified Selected Day Agenda Panel (Desktop side panel / Mobile stacked card) */}
                        {view === 'month' && (
                            <aside aria-label={`Events on ${selectedDate}`} className="tcds-card space-y-3 p-4">
                                <div className="flex items-start justify-between gap-2 border-b border-[var(--border-default)] pb-3">
                                    <div>
                                        <h3 className="text-sm font-bold text-[var(--ink-primary)]">
                                            {dateHeading(selectedDate, { weekday: 'short', month: 'long', day: 'numeric', year: 'numeric' })}
                                        </h3>
                                        <p className="text-xs text-[var(--ink-secondary)]">
                                            {selectedDayEvents.length} event{selectedDayEvents.length === 1 ? '' : 's'} · Click an item for details
                                        </p>
                                    </div>
                                    {canCreateAny && (
                                        <button
                                            type="button"
                                            onClick={openCreateDialog}
                                            className="inline-flex min-h-9 shrink-0 items-center gap-1 rounded-lg border border-[var(--border-control)] bg-[var(--surface-card)] px-2.5 text-xs font-semibold text-[var(--brand-ink)] hover:border-[var(--brand-primary)] hover:bg-[var(--brand-soft)]"
                                        >
                                            <Plus size={13} aria-hidden="true" />
                                            <span>Add</span>
                                        </button>
                                    )}
                                </div>

                                <div className="space-y-2">
                                    {selectedDayEvents.length > 0 ? (
                                        selectedDayEvents.map((event) => {
                                            const isCancelled = event.status === 'cancelled';
                                            return (
                                                <div
                                                    key={event.id}
                                                    data-event-status={event.status}
                                                    tabIndex={0}
                                                    role="button"
                                                    onClick={() => setActiveEvent(event)}
                                                    onKeyDown={(e) => {
                                                        if (e.key === 'Enter' || e.key === ' ') {
                                                            e.preventDefault();
                                                            setActiveEvent(event);
                                                        }
                                                    }}
                                                    className={`group cursor-pointer rounded-lg border p-3 transition-colors hover:border-[var(--brand-primary)] ${
                                                        isCancelled
                                                            ? 'border-rose-300 bg-rose-50/40 dark:border-rose-900 dark:bg-rose-950/20'
                                                            : 'border-[var(--border-default)] bg-[var(--surface-recessed)]'
                                                    }`}
                                                >
                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                        <span className="rounded-full bg-[var(--surface-card)] px-2 py-0.5 text-[11px] font-semibold text-[var(--ink-secondary)]">
                                                            {bucketLabel(event.calendar_bucket)}
                                                        </span>
                                                        {isCancelled && (
                                                            <span className="rounded-full border border-rose-300 bg-rose-100 px-2 py-0.5 text-[11px] font-bold uppercase text-rose-900">
                                                                Cancelled
                                                            </span>
                                                        )}
                                                        {event.priority !== 'normal' && (
                                                            <span className={`rounded-full border px-2 py-0.5 text-[11px] font-bold uppercase ${getPriorityBadgeClass(event.priority)}`}>
                                                                {humanize(event.priority)}
                                                            </span>
                                                        )}
                                                    </div>
                                                    <div className={`mt-1.5 text-sm font-bold ${isCancelled ? 'text-rose-900/80 line-through dark:text-rose-200/80' : 'text-[var(--ink-primary)] group-hover:text-[var(--brand-ink)]'}`}>
                                                        {event.title}
                                                    </div>
                                                    <div className="mt-0.5 text-xs text-[var(--ink-secondary)]">
                                                        {event.all_day ? 'All day' : formatTimeOnly(event.starts_at, timezone)}
                                                        {event.location ? ` · ${event.location}` : ''}
                                                    </div>
                                                    {event.action_url && (
                                                        <Link
                                                            href={event.action_url}
                                                            onClick={(e) => e.stopPropagation()}
                                                            className="mt-2 inline-flex items-center gap-1 text-xs font-bold text-[var(--brand-ink)] hover:underline"
                                                        >
                                                            <span>Open Work Request</span>
                                                            <ExternalLink size={12} aria-hidden="true" />
                                                        </Link>
                                                    )}
                                                </div>
                                            );
                                        })
                                    ) : (
                                        <div className="py-6 text-center">
                                            <p className="text-xs text-[var(--ink-secondary)]">No events scheduled on this date.</p>
                                            {canCreateAny && (
                                                <button
                                                    type="button"
                                                    onClick={openCreateDialog}
                                                    className="mt-2 text-xs font-semibold text-[var(--brand-ink)] hover:underline"
                                                >
                                                    + Schedule an event for this day
                                                </button>
                                            )}
                                        </div>
                                    )}
                                </div>
                            </aside>
                        )}
                    </div>
                ) : (
                    /* History / Archive Paginated List */
                    <section
                        aria-label={section === 'history' ? 'Calendar history' : 'Calendar archive'}
                        data-calendar-section={section}
                        className="municipal-panel overflow-hidden"
                    >
                        <div className="border-b border-slate-100 px-4 py-3 dark:border-slate-700 sm:px-5 sm:py-4">
                            <h2 className="font-bold text-slate-950 dark:text-slate-100">
                                {section === 'history' ? 'History' : 'Archive'}
                            </h2>
                        </div>
                        <div className="divide-y divide-slate-100 dark:divide-slate-700">
                            {activeRecordSet.items.map((event) => {
                                const isCancelled = event.status === 'cancelled';
                                return (
                                    <article
                                        key={event.id}
                                        data-event-status={event.status}
                                        className={`flex min-w-0 flex-col gap-3 px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-5 ${
                                            isCancelled ? 'bg-rose-50/40 dark:bg-rose-950/20' : ''
                                        }`}
                                    >
                                        <div className="min-w-0">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-bold text-slate-700 dark:bg-slate-800 dark:text-slate-200">
                                                    {bucketLabel(event.calendar_bucket)}
                                                </span>
                                                {isCancelled ? (
                                                    <span className="rounded-full border border-rose-300 bg-rose-100 px-2.5 py-0.5 text-xs font-bold uppercase text-rose-900 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-200">
                                                        Cancelled
                                                    </span>
                                                ) : (
                                                    <span className="rounded-full border border-slate-300 bg-slate-50 px-2.5 py-0.5 text-xs font-bold uppercase text-slate-700 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-200">
                                                        {humanize(event.status)}
                                                    </span>
                                                )}
                                                {event.is_archived && (
                                                    <span className="rounded-full border border-amber-300 bg-amber-50 px-2.5 py-0.5 text-xs font-bold uppercase text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                                                        Archived
                                                    </span>
                                                )}
                                                {!event.is_archived && event.is_past && event.status === 'scheduled' && (
                                                    <span className="rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-xs font-semibold uppercase text-slate-600 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-300">
                                                        Past
                                                    </span>
                                                )}
                                                {!event.is_manual && (
                                                    <span className="text-xs font-semibold text-slate-500">
                                                        Source-owned (read-only)
                                                    </span>
                                                )}
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() => setActiveEvent(event)}
                                                className={`mt-2 block text-left font-bold hover:underline ${
                                                    isCancelled ? 'text-rose-900/80 line-through dark:text-rose-200/80' : 'text-slate-950 dark:text-slate-100'
                                                }`}
                                            >
                                                {event.title}
                                            </button>
                                            <div className="mt-1 text-sm text-slate-500 dark:text-slate-400">
                                                {formatDate(event.starts_at, timezone)}
                                                {event.ends_at ? ` – ${formatDate(event.ends_at, timezone)}` : ''}
                                                {event.department ? ` • ${event.department.short_name || event.department.name}` : ''}
                                            </div>
                                            {event.archived_at && (
                                                <div className="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                                    Archived {formatDate(event.archived_at, timezone)}
                                                </div>
                                            )}
                                        </div>
                                        <div className="flex shrink-0 flex-wrap items-center gap-2">
                                            <button
                                                type="button"
                                                onClick={() => setActiveEvent(event)}
                                                className="inline-flex min-h-[40px] items-center rounded-xl border border-slate-300 px-3 py-1.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 dark:border-slate-600 dark:text-slate-200"
                                            >
                                                Details
                                            </button>
                                            {event.can_archive && (
                                                <button
                                                    type="button"
                                                    disabled={mutating}
                                                    onClick={() => handleArchiveEvent(event)}
                                                    className="inline-flex min-h-[40px] items-center gap-1.5 rounded-xl border border-slate-300 px-3 py-1.5 text-sm font-bold text-slate-800 hover:bg-slate-100 dark:border-slate-600 dark:text-slate-100"
                                                >
                                                    <Archive size={14} aria-hidden="true" />
                                                    Archive
                                                </button>
                                            )}
                                            {event.can_restore && (
                                                <button
                                                    type="button"
                                                    disabled={mutating}
                                                    onClick={() => handleRestoreEvent(event)}
                                                    className="municipal-primary-button inline-flex min-h-[40px] items-center gap-1.5 px-3 py-1.5 text-sm"
                                                >
                                                    <RotateCcw size={14} aria-hidden="true" />
                                                    Restore
                                                </button>
                                            )}
                                            {event.action_url && (
                                                <Link
                                                    href={event.action_url}
                                                    className="inline-flex min-h-[40px] items-center gap-1 rounded-xl border border-slate-300 px-3 py-1.5 text-sm font-bold text-slate-700 hover:bg-slate-50 dark:border-slate-600 dark:text-slate-200"
                                                >
                                                    Open <ExternalLink size={13} aria-hidden="true" />
                                                </Link>
                                            )}
                                        </div>
                                    </article>
                                );
                            })}
                            {activeRecordSet.items.length === 0 && (
                                <div className="municipal-empty m-4 text-base">
                                    {section === 'history'
                                        ? 'No past or cancelled events match your current filters.'
                                        : 'No archived events match your current filters.'}
                                </div>
                            )}
                        </div>
                        {activeRecordSet.pagination.last_page > 1 && (
                            <nav aria-label={`${section} pagination`} className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 px-4 py-3 dark:border-slate-700">
                                <span className="text-xs text-slate-500">
                                    Page {activeRecordSet.pagination.current_page} of {activeRecordSet.pagination.last_page}
                                </span>
                                <div className="flex gap-2">
                                    <button
                                        type="button"
                                        disabled={activeRecordSet.pagination.current_page <= 1}
                                        onClick={() =>
                                            router.get(
                                                '/calendar',
                                                buildQuery({
                                                    [section === 'archive' ? 'archive_page' : 'history_page']: activeRecordSet.pagination.current_page - 1,
                                                }),
                                                { preserveState: true, preserveScroll: true },
                                            )
                                        }
                                        className="min-h-[40px] rounded-lg border border-slate-300 px-3 text-xs font-semibold disabled:opacity-50"
                                    >
                                        Previous
                                    </button>
                                    <button
                                        type="button"
                                        disabled={activeRecordSet.pagination.current_page >= activeRecordSet.pagination.last_page}
                                        onClick={() =>
                                            router.get(
                                                '/calendar',
                                                buildQuery({
                                                    [section === 'archive' ? 'archive_page' : 'history_page']: activeRecordSet.pagination.current_page + 1,
                                                }),
                                                { preserveState: true, preserveScroll: true },
                                            )
                                        }
                                        className="min-h-[40px] rounded-lg border border-slate-300 px-3 text-xs font-semibold disabled:opacity-50"
                                    >
                                        Next
                                    </button>
                                </div>
                            </nav>
                        )}
                    </section>
                )}
            </div>

            <CalendarEventDetails
                event={activeEvent}
                timezone={timezone}
                onClose={() => {
                    setLifecycleConflict(null);
                    setActiveEvent(null);
                }}
                onEdit={openEditDialog}
                onCancelEvent={handleCancelEvent}
                onArchiveEvent={handleArchiveEvent}
                onRestoreEvent={handleRestoreEvent}
                conflictError={lifecycleConflict}
                onReloadLatest={reloadLatestCalendar}
                busy={mutating}
            />

            <CalendarManualEventDialog
                open={editorOpen}
                event={editingEvent}
                permissions={permissions}
                anchorDate={selectedDate}
                activeView={view}
                onClose={() => {
                    setEditorOpen(false);
                    setEditingEvent(null);
                }}
            />

            <CalendarAuthorityDialog
                open={authorityOpen}
                permissions={permissions}
                delegations={delegations}
                globalAssignment={globalAssignment}
                onClose={() => setAuthorityOpen(false)}
            />
        </AppLayout>
    );
}

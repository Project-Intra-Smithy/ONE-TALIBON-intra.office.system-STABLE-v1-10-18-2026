import { router } from '@inertiajs/react';
import { useEffect, useState, type FormEvent } from 'react';
import { Button, Dialog } from '../ui';
import type { CalendarEvent, CalendarPermissions } from '../../pages/Calendar/Index';

type EventScope = 'personal' | 'office' | 'municipality';
type EventPriority = 'normal' | 'high' | 'urgent';

type Draft = {
    scope: EventScope;
    title: string;
    description: string;
    priority: EventPriority;
    location: string;
    startDate: string;
    endDate: string;
    startDateTime: string;
    endDateTime: string;
    all_day: boolean;
};

function manilaDate(iso?: string | null, fallback = ''): string {
    if (!iso || Number.isNaN(Date.parse(iso))) return fallback;
    return new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Manila',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(new Date(iso));
}

function manilaDateTime(iso?: string | null, fallbackDate = ''): string {
    if (!iso || Number.isNaN(Date.parse(iso))) {
        return fallbackDate ? `${fallbackDate}T09:00` : '';
    }
    return new Intl.DateTimeFormat('sv-SE', {
        timeZone: 'Asia/Manila',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    })
        .format(new Date(iso))
        .replace(' ', 'T');
}

function defaultScope(permissions: CalendarPermissions): EventScope {
    if (permissions.personal) return 'personal';
    if (permissions.office) return 'office';
    return 'municipality';
}

function buildDraft(event: CalendarEvent | null, permissions: CalendarPermissions, anchorDate: string): Draft {
    if (!event) {
        return {
            scope: defaultScope(permissions),
            title: '',
            description: '',
            priority: 'normal',
            location: '',
            startDate: anchorDate,
            endDate: anchorDate,
            startDateTime: anchorDate ? `${anchorDate}T09:00` : '',
            endDateTime: anchorDate ? `${anchorDate}T10:00` : '',
            all_day: false,
        };
    }

    const bucket = event.calendar_bucket === 'office'
        ? 'office'
        : event.calendar_bucket === 'municipality'
          ? 'municipality'
          : 'personal';

    return {
        scope: bucket,
        title: event.title,
        description: event.description ?? '',
        priority: event.priority === 'urgent' || event.priority === 'high' ? event.priority : 'normal',
        location: event.location ?? '',
        startDate: manilaDate(event.starts_at, anchorDate),
        endDate: manilaDate(event.ends_at ?? event.starts_at, anchorDate),
        startDateTime: manilaDateTime(event.starts_at, anchorDate),
        endDateTime: event.ends_at ? manilaDateTime(event.ends_at, anchorDate) : '',
        all_day: Boolean(event.all_day),
    };
}

const scopeLabels: Record<EventScope, string> = {
    personal: 'Personal (Private — only visible to you)',
    office: 'My Office (Shared with your office)',
    municipality: 'Municipal (Shared across all offices)',
};

export default function CalendarManualEventDialog({
    open,
    event,
    permissions,
    anchorDate,
    activeView,
    onClose,
}: {
    open: boolean;
    event: CalendarEvent | null;
    permissions: CalendarPermissions;
    anchorDate: string;
    activeView: string;
    onClose: () => void;
}) {
    const [draft, setDraft] = useState<Draft>(() => buildDraft(event, permissions, anchorDate));
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const [conflictMessage, setConflictMessage] = useState<string | null>(null);

    useEffect(() => {
        if (open) {
            setDraft(buildDraft(event, permissions, anchorDate));
            setErrors([]);
            setConflictMessage(null);
            setBusy(false);
        }
    }, [open, event, anchorDate, permissions.personal, permissions.office, permissions.municipality]);

    const availableScopes = (['personal', 'office', 'municipality'] as const).filter(
        (scope) => permissions[scope],
    );

    const handleReloadLatest = () => {
        setConflictMessage(null);
        router.reload({
            onFinish: () => onClose(),
        });
    };

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        setErrors([]);
        setConflictMessage(null);

        const startsAt = draft.all_day
            ? (draft.startDate ? `${draft.startDate}T00:00:00+08:00` : '')
            : (draft.startDateTime ? `${draft.startDateTime}:00+08:00` : '');
        const endsAt = draft.all_day
            ? (draft.endDate ? `${draft.endDate}T23:59:59+08:00` : null)
            : (draft.endDateTime ? `${draft.endDateTime}:00+08:00` : null);

        if (!draft.title.trim()) {
            setErrors(['Title is required.']);
            return;
        }
        if (!startsAt) {
            setErrors(['Start date/time is required.']);
            return;
        }
        if (endsAt && Date.parse(endsAt) < Date.parse(startsAt)) {
            setErrors(['Event end time must not precede start time.']);
            return;
        }

        const payload: Record<string, string | number | boolean | null> = {
            scope: draft.scope,
            title: draft.title.trim(),
            description: draft.description.trim() || null,
            priority: draft.priority,
            location: draft.location.trim() || null,
            starts_at: startsAt,
            ends_at: endsAt,
            all_day: draft.all_day,
            view: activeView,
        };

        if (event) {
            payload.revision = event.revision ?? 1;
        }

        setBusy(true);
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setBusy(false);
                onClose();
            },
            onError: (serverErrors: Record<string, string>) => {
                setBusy(false);
                if (serverErrors.conflict) {
                    setConflictMessage(serverErrors.conflict);
                    return;
                }
                const list = Object.values(serverErrors).filter(Boolean);
                setErrors(list.length ? list : ['Unable to save calendar event. Please check your inputs.']);
            },
            onFinish: () => setBusy(false),
        };

        if (event) {
            router.put(`/calendar/events/${event.id}`, payload, options);
        } else {
            router.post('/calendar/events', payload, options);
        }
    };

    return (
        <Dialog
            open={open}
            onClose={onClose}
            title={event ? 'Edit Calendar Event' : 'New Calendar Event'}
            description="All dates and times use Philippine Standard Time (Asia/Manila)."
            footer={
                <div className="flex flex-wrap justify-end gap-2">
                    <Button variant="secondary" type="button" onClick={onClose} disabled={busy}>
                        Close
                    </Button>
                    {conflictMessage ? (
                        <Button variant="primary" type="button" onClick={handleReloadLatest}>
                            Reload Latest Event
                        </Button>
                    ) : (
                        <Button variant="primary" type="submit" form="calendar-manual-event-form" disabled={busy}>
                            {busy ? 'Saving…' : event ? 'Save Changes' : 'Create Event'}
                        </Button>
                    )}
                </div>
            }
        >
            <form id="calendar-manual-event-form" onSubmit={handleSubmit} className="space-y-4 text-sm">
                {conflictMessage && (
                    <div
                        role="alert"
                        data-conflict-banner="true"
                        className="rounded-lg border border-amber-400 bg-amber-50 px-3 py-2.5 text-xs font-medium text-amber-950 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100"
                    >
                        <p className="font-bold">Edit conflict detected</p>
                        <p className="mt-1">{conflictMessage}</p>
                    </div>
                )}

                {errors.length > 0 && (
                    <div
                        role="alert"
                        className="rounded-lg border border-rose-300 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-900 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
                    >
                        {errors.map((err) => (
                            <p key={err}>{err}</p>
                        ))}
                    </div>
                )}

                <div>
                    <label htmlFor="cal-event-scope" className="block text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">
                        Calendar
                    </label>
                    {event ? (
                        <p className="mt-1 rounded-lg border border-[var(--border-default)] bg-[var(--surface-recessed)] px-3 py-2 font-semibold text-[var(--ink-primary)]">
                            {scopeLabels[draft.scope]}
                        </p>
                    ) : (
                        <select
                            id="cal-event-scope"
                            value={draft.scope}
                            onChange={(e) => setDraft({ ...draft, scope: e.target.value as EventScope })}
                            className="mt-1 w-full min-h-[44px] rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-700/20 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100"
                        >
                            {availableScopes.map((scope) => (
                                <option key={scope} value={scope}>
                                    {scopeLabels[scope]}
                                </option>
                            ))}
                        </select>
                    )}
                </div>

                <div>
                    <label htmlFor="cal-event-title" className="block text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">
                        Title
                    </label>
                    <input
                        id="cal-event-title"
                        type="text"
                        required
                        maxLength={190}
                        value={draft.title}
                        onChange={(e) => setDraft({ ...draft, title: e.target.value })}
                        placeholder="e.g., Office budget review"
                        className="mt-1 w-full min-h-[44px] rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-700/20 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100"
                    />
                </div>

                <label className="flex min-h-[44px] cursor-pointer items-center gap-2.5 text-sm font-semibold text-[var(--ink-primary)]">
                    <input
                        id="cal-event-all-day"
                        type="checkbox"
                        checked={draft.all_day}
                        onChange={(e) => setDraft({ ...draft, all_day: e.target.checked })}
                        className="h-4 w-4 rounded accent-[#145a43]"
                    />
                    <span>All-day event</span>
                </label>

                <div className="grid gap-3 sm:grid-cols-2">
                    {draft.all_day ? (
                        <>
                            <div>
                                <label htmlFor="cal-event-start-date" className="block text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">
                                    Start Date
                                </label>
                                <input
                                    id="cal-event-start-date"
                                    type="date"
                                    required
                                    value={draft.startDate}
                                    onChange={(e) =>
                                        setDraft({
                                            ...draft,
                                            startDate: e.target.value,
                                            endDate: draft.endDate && draft.endDate >= e.target.value ? draft.endDate : e.target.value,
                                        })
                                    }
                                    className="mt-1 w-full min-h-[44px] rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100"
                                />
                            </div>
                            <div>
                                <label htmlFor="cal-event-end-date" className="block text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">
                                    End Date
                                </label>
                                <input
                                    id="cal-event-end-date"
                                    type="date"
                                    value={draft.endDate}
                                    onChange={(e) => setDraft({ ...draft, endDate: e.target.value })}
                                    className="mt-1 w-full min-h-[44px] rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100"
                                />
                            </div>
                        </>
                    ) : (
                        <>
                            <div>
                                <label htmlFor="cal-event-start-dt" className="block text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">
                                    Starts (Asia/Manila)
                                </label>
                                <input
                                    id="cal-event-start-dt"
                                    type="datetime-local"
                                    required
                                    value={draft.startDateTime}
                                    onChange={(e) => setDraft({ ...draft, startDateTime: e.target.value })}
                                    className="mt-1 w-full min-h-[44px] rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100"
                                />
                            </div>
                            <div>
                                <label htmlFor="cal-event-end-dt" className="block text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">
                                    Ends (Optional)
                                </label>
                                <input
                                    id="cal-event-end-dt"
                                    type="datetime-local"
                                    value={draft.endDateTime}
                                    onChange={(e) => setDraft({ ...draft, endDateTime: e.target.value })}
                                    className="mt-1 w-full min-h-[44px] rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100"
                                />
                            </div>
                        </>
                    )}
                </div>

                <div className="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label htmlFor="cal-event-priority" className="block text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">
                            Priority
                        </label>
                        <select
                            id="cal-event-priority"
                            value={draft.priority}
                            onChange={(e) => setDraft({ ...draft, priority: e.target.value as EventPriority })}
                            className="mt-1 w-full min-h-[44px] rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100"
                        >
                            <option value="normal">Normal</option>
                            <option value="high">High</option>
                            <option value="urgent">Urgent</option>
                        </select>
                    </div>
                    <div>
                        <label htmlFor="cal-event-location" className="block text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">
                            Location (Optional)
                        </label>
                        <input
                            id="cal-event-location"
                            type="text"
                            maxLength={255}
                            value={draft.location}
                            onChange={(e) => setDraft({ ...draft, location: e.target.value })}
                            placeholder="e.g., Conference Room A"
                            className="mt-1 w-full min-h-[44px] rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100"
                        />
                    </div>
                </div>

                <div>
                    <label htmlFor="cal-event-description" className="block text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">
                        Notes / Description (Optional)
                    </label>
                    <textarea
                        id="cal-event-description"
                        rows={3}
                        maxLength={2000}
                        value={draft.description}
                        onChange={(e) => setDraft({ ...draft, description: e.target.value })}
                        className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100"
                    />
                </div>
            </form>
        </Dialog>
    );
}

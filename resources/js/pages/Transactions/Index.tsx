import Dialog from '../../components/ui/Dialog';
import { WorkRequestCreateForm, type WorkRequestCreateProps } from './Create';
import { Link, router, usePage } from '@inertiajs/react';
import { ArrowRight, FileText, Plus, RotateCcw, Search, ShieldCheck } from 'lucide-react';
import { type FormEvent, useEffect, useId, useState } from 'react';
import StaffWorkloadTable from '../../components/work-queue/StaffWorkloadTable';
import ValidationDelegatesDialog from '../../components/work-queue/ValidationDelegatesDialog';
import type { Filters, Office, Paginator, ScopeGroup, StaffWorkload, ValidationDelegatesWorkspace, WorkItem, WorkOverview } from '../../components/work-queue/types';
import { EmptyState, PageHeader, StatusBadge, toneForWorkState } from '../../components/ui';
import AppLayout from '../../layouts/AppLayout';
import { formatDatePH, humanizeSlug } from '../../lib/format';
import { withReturnContext } from '../../navigation/returnContext';

type Props = {
    records: Paginator;
    filters: Filters;
    scopeGroups: ScopeGroup[];
    filterOptions: { statuses: string[]; priorities: string[]; offices: Office[] };
    experience: {
        profile: string;
        department: { id: number; code: string; name: string; shortName?: string | null };
        hasOfficeScope: boolean;
    };
    staffWorkload: StaffWorkload[];
    overview?: WorkOverview;
    originDeliveryQueueAvailable?: boolean;
    creationOptions?: Pick<
        WorkRequestCreateProps,
        | 'departments'
        | 'assignableEmployees'
        | 'actorDepartmentId'
        | 'actorEmployeeId'
        | 'intraOfficeDirectEnabled'
        | 'requestCategories'
        | 'actionOptions'
        | 'priorityLabels'
        | 'directionOptions'
        | 'routingPurposeOptions'
        | 'informationalActions'
    > | null;
    validationDelegates?: ValidationDelegatesWorkspace | null;
};

const TERMINAL_WORK_STATUSES = new Set(['closed', 'completed', 'cancelled', 'rejected', 'archived', 'disapproved', 'released']);

export default function Index({ records, filters, scopeGroups, filterOptions, experience, staffWorkload, overview, originDeliveryQueueAvailable = false, creationOptions, validationDelegates }: Props) {
    const page = usePage();
    const [showCreate, setShowCreate] = useState(false);
    const [showDelegates, setShowDelegates] = useState(false);
    const currentView = filters.view || 'overview';
    const [search, setSearch] = useState(filters.search);
    const [status, setStatus] = useState(filters.status);
    const [priority, setPriority] = useState(filters.priority);
    const [officeId, setOfficeId] = useState(filters.office_id ? String(filters.office_id) : '');

    const searchId = useId();
    const statusId = useId();
    const priorityId = useId();
    const officeSelectId = useId();

    const allQueues = scopeGroups.flatMap((group) => group.views);
    const currentQueue = allQueues.find((view) => view.key === currentView);
    const currentTitle = currentView === 'overview' ? 'Work Overview' : currentQueue?.label || 'Work Requests';
    const hasActiveFilters = Boolean(search || status || priority || officeId);
    const overviewSections = Object.entries(overview?.previews ?? {})
        .map(([key, items]) => {
            const queue = allQueues.find((view) => view.key === key);
            return {
                key,
                label: queue?.label || humanizeSlug(key),
                count: queue?.count ?? items.length,
                items,
            };
        })
        .filter((section) => section.items.length > 0);
    const completedQueue = allQueues.find((view) => view.key === 'recently_completed');

    useEffect(() => {
        setSearch(filters.search);
        setStatus(filters.status);
        setPriority(filters.priority);
        setOfficeId(filters.office_id ? String(filters.office_id) : '');
    }, [filters.search, filters.status, filters.priority, filters.office_id]);

    const queryData = (overrides: Partial<Filters> = {}) => {
        const next = {
            view: overrides.view ?? currentView,
            search: overrides.search ?? search,
            status: overrides.status ?? status,
            priority: overrides.priority ?? priority,
            office_id: overrides.office_id ?? (officeId ? Number(officeId) : null),
        };
        return Object.fromEntries(
            Object.entries(next).filter(([, value]) => value !== '' && value !== null && value !== undefined),
        );
    };

    const applyFilters = (event: FormEvent) => {
        event.preventDefault();
        const targetView = currentView === 'overview'
            ? (experience.hasOfficeScope ? 'office_queue' : 'all')
            : currentView;
        router.get('/transactions', queryData({ view: targetView }), { preserveState: true, preserveScroll: true, replace: true });
    };

    const selectView = (view: string) => {
        router.get('/transactions', queryData({ view }), { preserveState: true, preserveScroll: true, replace: true });
    };

    const clearFilters = () => {
        setSearch('');
        setStatus('');
        setPriority('');
        setOfficeId('');
        router.get('/transactions', { view: currentView }, { preserveState: true, preserveScroll: true, replace: true });
    };

    return (
        <AppLayout title="Work Requests">
            <div className="mx-auto max-w-[1440px] space-y-4 px-4 py-5 sm:px-6">
                {/* Compact single-row PageHeader */}
                <PageHeader
                    eyebrow="Work Requests"
                    title={currentView === 'overview' ? 'Work Requests Overview' : currentTitle}
                    subtitle={`${experience.department.shortName || experience.department.name} · ${experience.hasOfficeScope ? 'Manage incoming office work, personal assignments, outgoing requests, and completed records.' : 'Track requests assigned to you, sent by you, and completed work.'}`}
                    actions={
                        <div className="flex flex-wrap items-center gap-2">
                            {creationOptions ? <button type="button" onClick={() => setShowCreate(true)} className="municipal-primary-button">
                                <Plus size={16} aria-hidden="true" />
                                New Work Request
                            </button> : creationOptions === undefined ? <Link href="/transactions/create" className="municipal-primary-button">
                                <Plus size={16} aria-hidden="true" />
                                <span>New Work Request</span>
                            </Link> : null}
                            {validationDelegates?.can_manage && (
                                <button type="button" onClick={() => setShowDelegates(true)} className="municipal-secondary-button">
                                    <ShieldCheck size={15} aria-hidden="true" />
                                    <span>Validation Alternates</span>
                                </button>
                            )}
                            {originDeliveryQueueAvailable && (
                                <Link href="/work-requests/origin-delivery-exceptions" className="municipal-secondary-button">
                                    Origin notice exceptions
                                </Link>
                            )}
                        </div>
                    }
                />

                {/* Horizontal scrollable tabs on phone; single-row wrap on sm+ */}
                <nav
                    aria-label="Work Request queues"
                    className="flex flex-nowrap items-center gap-1.5 overflow-x-auto border-b border-[var(--border-default)] pb-2.5 sm:flex-wrap sm:overflow-visible"
                >
                    <button
                        type="button"
                        aria-pressed={currentView === 'overview'}
                        onClick={() => selectView('overview')}
                        className={`inline-flex min-h-11 shrink-0 items-center gap-2 whitespace-nowrap rounded-lg border px-3 py-2 text-sm font-semibold transition-colors ${
                            currentView === 'overview'
                                ? 'border-[var(--brand-primary)] bg-[var(--brand-soft)] text-[var(--ink-primary)]'
                                : 'border-transparent bg-transparent text-[var(--ink-secondary)] hover:bg-[var(--surface-hover)] hover:text-[var(--ink-primary)]'
                        }`}
                    >
                        <span>Overview</span>
                    </button>
                    {allQueues.map((view) => {
                        const active = currentView === view.key;
                        const pillTone = view.key === 'overdue'
                            ? 'bg-[var(--status-danger-bg)] text-[var(--status-danger-fg)]'
                            : view.key === 'needs_my_action' || view.key === 'needs_action'
                                ? 'bg-[var(--status-warn-bg)] text-[var(--status-warn-fg)]'
                                : active
                                    ? 'bg-[var(--brand-primary)] text-white'
                                    : 'bg-[var(--surface-recessed)] text-[var(--ink-secondary)]';
                        return (
                            <button
                                key={view.key}
                                type="button"
                                aria-pressed={active}
                                onClick={() => selectView(view.key)}
                                className={`inline-flex min-h-11 shrink-0 items-center gap-2 whitespace-nowrap rounded-lg border px-3 py-2 text-sm font-semibold transition-colors ${
                                    active
                                        ? 'border-[var(--brand-primary)] bg-[var(--brand-soft)] text-[var(--ink-primary)]'
                                        : 'border-transparent bg-transparent text-[var(--ink-secondary)] hover:bg-[var(--surface-hover)] hover:text-[var(--ink-primary)]'
                                }`}
                            >
                                <span>{view.label}</span>
                                <span className={`rounded-full px-2 py-0.5 text-xs font-bold [font-variant-numeric:tabular-nums] ${pillTone}`}>
                                    {view.count}
                                </span>
                            </button>
                        );
                    })}
                </nav>

                {/* Compact single-row filter bar */}
                <search>
                    <form
                        onSubmit={applyFilters}
                        aria-label="Filter Work Requests"
                        className="tcds-card flex flex-wrap items-end gap-2.5 p-3"
                    >
                        <div className="min-w-[14rem] flex-1">
                            <label htmlFor={searchId} className="sr-only">
                                Filter by reference, subject, office, or assignee
                            </label>
                            <div className="relative">
                                <Search
                                    size={16}
                                    aria-hidden="true"
                                    className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--ink-secondary)]"
                                />
                                <input
                                    id={searchId}
                                    type="search"
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="Filter by ID, subject, assignee…"
                                    className="tcds-input pl-9"
                                />
                            </div>
                        </div>

                        <div className="w-full sm:w-44">
                            <label htmlFor={statusId} className="sr-only">Status</label>
                            <select
                                id={statusId}
                                value={status}
                                onChange={(e) => setStatus(e.target.value)}
                                className="tcds-input"
                            >
                                <option value="">Status: All</option>
                                {filterOptions.statuses.map((val) => (
                                    <option key={val} value={val}>{humanizeSlug(val)}</option>
                                ))}
                            </select>
                        </div>

                        <div className="w-full sm:w-40">
                            <label htmlFor={priorityId} className="sr-only">Priority</label>
                            <select
                                id={priorityId}
                                value={priority}
                                onChange={(e) => setPriority(e.target.value)}
                                className="tcds-input"
                            >
                                <option value="">Priority: All</option>
                                {filterOptions.priorities.map((val) => (
                                    <option key={val} value={val}>{humanizeSlug(val)}</option>
                                ))}
                            </select>
                        </div>

                        {filterOptions.offices.length > 1 && (
                            <div className="w-full sm:w-44">
                                <label htmlFor={officeSelectId} className="sr-only">Office</label>
                                <select
                                    id={officeSelectId}
                                    value={officeId}
                                    onChange={(e) => setOfficeId(e.target.value)}
                                    className="tcds-input"
                                >
                                    <option value="">Office: All</option>
                                    {filterOptions.offices.map((office) => (
                                        <option key={office.id} value={office.id}>{office.shortName || office.name}</option>
                                    ))}
                                </select>
                            </div>
                        )}

                        <div className="flex items-center gap-2">
                            <button type="submit" className="municipal-primary-button">
                                Apply
                            </button>
                            {hasActiveFilters && (
                                <button type="button" onClick={clearFilters} className="municipal-secondary-button">
                                    <RotateCcw size={15} aria-hidden="true" />
                                    <span>Reset</span>
                                </button>
                            )}
                        </div>
                    </form>
                </search>

                {/* Live operational register visible above the fold */}
                {currentView === 'staff_workload' ? (
                    <StaffWorkloadTable rows={staffWorkload} />
                ) : currentView === 'overview' ? (
                    overviewSections.length === 0 ? (
                        <EmptyState
                            icon={<FileText size={24} aria-hidden="true" />}
                            title="No active work requests right now"
                            description="Active office arrivals, assigned items, and pending requests appear here automatically."
                            action={
                                completedQueue && completedQueue.count > 0 ? (
                                    <button type="button" onClick={() => selectView('recently_completed')} className="municipal-secondary-button">
                                        <span>View Completed ({completedQueue.count})</span>
                                        <ArrowRight size={14} aria-hidden="true" />
                                    </button>
                                ) : undefined
                            }
                        />
                    ) : (
                        <div className="space-y-4">
                            {overviewSections.map((section) => (
                                <section key={section.key} aria-labelledby={`work-overview-${section.key}`}>
                                    <div className="mb-2 flex flex-wrap items-center justify-between gap-2 px-1 text-xs font-medium text-[var(--ink-secondary)]">
                                        <h2 id={`work-overview-${section.key}`} className="text-sm font-bold text-[var(--ink-primary)]">
                                            {section.label}
                                        </h2>
                                        <button
                                            type="button"
                                            onClick={() => selectView(section.key)}
                                            className="inline-flex items-center gap-1 text-xs font-semibold text-[var(--brand-ink)] hover:underline"
                                        >
                                            <span>View all ({section.count})</span>
                                            <ArrowRight size={13} aria-hidden="true" />
                                        </button>
                                    </div>
                                    <WorkRequestTable items={section.items} pageUrl={page.url} labelId={`work-overview-${section.key}`} />
                                </section>
                            ))}
                        </div>
                    )
                ) : records.data.length === 0 ? (
                    <EmptyState
                        icon={<FileText size={24} aria-hidden="true" />}
                        title={`No items in ${currentTitle}`}
                        description={
                            hasActiveFilters
                                ? 'No work requests match your current search or filter settings.'
                                : 'There are currently no work requests queued in this view.'
                        }
                        action={
                            hasActiveFilters ? (
                                <button type="button" onClick={clearFilters} className="municipal-secondary-button">
                                    Clear filters
                                </button>
                            ) : creationOptions ? (
                                <button type="button" onClick={() => setShowCreate(true)} className="municipal-primary-button">
                                    <Plus size={15} aria-hidden="true" />
                                    <span>New Work Request</span>
                                </button>
                            ) : undefined
                        }
                    />
                ) : (
                    <section aria-labelledby="work-queue-caption">
                        <div className="mb-2 flex flex-wrap items-center justify-between gap-2 px-1 text-xs font-medium text-[var(--ink-secondary)]">
                            <h2 id="work-queue-caption" className="text-sm font-bold text-[var(--ink-primary)]">
                                {currentTitle}
                            </h2>
                            <span>
                                Showing {records.from ?? 1}–{records.to ?? records.data.length} of {records.total}
                            </span>
                        </div>
                        <WorkRequestTable items={records.data} pageUrl={page.url} labelId="work-queue-caption" />
                        {records.last_page > 1 && (
                            <nav aria-label="Work Request pages" className="mt-3 flex items-center justify-between gap-3 text-sm">
                                {records.prev_page_url ? (
                                    <Link href={records.prev_page_url} preserveState preserveScroll className="municipal-secondary-button">
                                        Previous
                                    </Link>
                                ) : (
                                    <span />
                                )}
                                <span className="text-xs font-semibold text-[var(--ink-secondary)]">
                                    Page {records.current_page} of {records.last_page}
                                </span>
                                {records.next_page_url ? (
                                    <Link href={records.next_page_url} preserveState preserveScroll className="municipal-secondary-button">
                                        Next
                                    </Link>
                                ) : (
                                    <span />
                                )}
                            </nav>
                        )}
                    </section>
                )}

            </div>
            {creationOptions && <Dialog open={showCreate} onClose={() => setShowCreate(false)} title="New Work Request" description="Route accountable work directly to an authorized municipal office." variant="drawer-right">
                <WorkRequestCreateForm {...creationOptions} compact onCancel={() => setShowCreate(false)} />
            </Dialog>}
            {validationDelegates?.can_manage && (
                <ValidationDelegatesDialog
                    open={showDelegates}
                    onClose={() => setShowDelegates(false)}
                    workspace={validationDelegates}
                    departmentName={experience.department.shortName || experience.department.name}
                />
            )}
        </AppLayout>
    );
}

function WorkRequestTable({ items, pageUrl, labelId }: { items: WorkItem[]; pageUrl: string; labelId: string }) {
    return (
        <div tabIndex={0} role="region" aria-labelledby={labelId} className="tcds-table-region">
            <table className="tcds-table" data-stack-mobile="true">
                <thead>
                    <tr>
                        <th scope="col">Reference &amp; Subject</th>
                        <th scope="col">Office / Assignee</th>
                        <th scope="col">Priority</th>
                        <th scope="col">Due</th>
                        <th scope="col">Status</th>
                        <th scope="col" className="text-right">Action</th>
                    </tr>
                </thead>
                <tbody>
                    {items.map((item) => {
                        const href = withReturnContext(`/transactions/${item.id}`, pageUrl, '/transactions');
                        const isOverdue = item.dueState === 'overdue';
                        const isTerminal = TERMINAL_WORK_STATUSES.has(item.status);
                        return (
                            <tr key={item.reference}>
                                <th scope="row" className="max-w-xs font-normal xl:max-w-md">
                                    <div className="flex flex-wrap items-center gap-1.5 font-mono text-xs font-bold text-[var(--brand-ink)]">
                                        <span>{item.sourceDocumentNo || item.reference}</span>
                                        {item.sourceDocumentNo && item.sourceDocumentNo !== item.reference && (
                                            <span className="font-normal text-[var(--ink-secondary)]">({item.reference})</span>
                                        )}
                                        {item.routingDirection && item.routingDirection !== 'internal' && (
                                            <span className="rounded bg-[var(--status-info-bg)] px-1.5 py-0.5 font-sans text-[10px] font-semibold uppercase tracking-wide text-[var(--status-info-fg)]">
                                                {humanizeSlug(item.routingDirection)}
                                            </span>
                                        )}
                                        {item.requestMode === 'intra_office_direct' && (
                                            <span className="rounded bg-[var(--brand-soft)] px-1.5 py-0.5 font-sans text-[10px] font-semibold uppercase tracking-wide text-[var(--brand-ink)]">
                                                Same-office
                                            </span>
                                        )}
                                    </div>
                                    <Link
                                        href={href}
                                        className="mt-0.5 block text-sm font-semibold leading-snug text-[var(--ink-primary)] hover:text-[var(--brand-primary)] hover:underline"
                                    >
                                        {item.title}
                                    </Link>
                                </th>
                                <td data-label="Assignee" className="whitespace-nowrap">
                                    <div className="min-w-0">
                                        <div className="text-sm font-medium text-[var(--ink-primary)]">
                                            {item.assignedEmployee?.name || 'Unassigned'}
                                        </div>
                                        <div className="text-xs text-[var(--ink-secondary)]">
                                            {item.currentOffice?.shortName || item.currentOffice?.name || '—'}
                                        </div>
                                    </div>
                                </td>
                                <td data-label="Priority" className="whitespace-nowrap">
                                    <StatusBadge tone={toneForWorkState(item.priority)}>
                                        {item.priorityLabel || humanizeSlug(item.priority)}
                                    </StatusBadge>
                                </td>
                                <td data-label="Due" className={`whitespace-nowrap text-xs font-medium xl:text-sm ${isOverdue ? 'font-bold text-[var(--status-danger-fg)]' : 'text-[var(--ink-secondary)]'}`}>
                                    {item.dueAt
                                        ? (isOverdue ? `Overdue · ${formatDatePH(item.dueAt, { month: 'short', day: 'numeric' })}` : formatDatePH(item.dueAt, { month: 'short', day: 'numeric' }))
                                        : (item.deadlineMode === 'none' ? 'Not indicated' : 'Not recorded')}
                                </td>
                                <td data-label="Status" className="whitespace-nowrap">
                                    <StatusBadge tone={toneForWorkState(item.status)}>
                                        {humanizeSlug(item.status)}
                                    </StatusBadge>
                                </td>
                                <td data-label="Action" className="whitespace-nowrap text-right">
                                    <Link
                                        href={href}
                                        className="inline-flex min-h-10 items-center gap-1 rounded-lg border border-[var(--border-control)] bg-[var(--surface-card)] px-2.5 py-1.5 text-xs font-semibold text-[var(--ink-primary)] transition-colors hover:border-[var(--brand-primary)] hover:bg-[var(--brand-soft)] xl:min-h-11 xl:px-3 xl:text-sm"
                                    >
                                        <span>{isTerminal || item.assignedEmployee ? 'Open' : 'Assign'}</span>
                                        <ArrowRight size={14} aria-hidden="true" />
                                    </Link>
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}

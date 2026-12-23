import { Link, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeft,
    Award,
    CalendarClock,
    CheckCircle2,
    ChevronRight,
    Clock3,
    FileText,
    HelpCircle,
    Info,
    MessageSquarePlus,
    Printer,
    Radio,
    RotateCcw,
    Send,
    UserRoundCheck,
    XCircle,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import EvidenceFields from '../../components/documents/EvidenceFields';
import EvidenceList, { type EvidencePayload } from '../../components/documents/EvidenceList';
import DrrasSlipPrintView from '../../components/transactions/DrrasSlipPrintView';
import {
    DrrasDispositionCard,
    DrrasIdentificationCard,
    DrrasRoutingTable,
    DrrasTechnicalReviewPanel,
} from '../../components/transactions/DrrasWorkspaceSections';
import type { DrrasPayload } from '../../components/transactions/drrasTypes';
import { StatusBadge, toneForWorkState } from '../../components/ui';
import RelatedWorkPanel from '../../components/workflow/RelatedWorkPanel';
import { useVisiblePolling } from '../../hooks/useVisiblePolling';
import AppLayout from '../../layouts/AppLayout';
import { formatDatePH, formatDateTimePH, humanizeSlug } from '../../lib/format';

type Dept = { id: number; code: string; name: string; short_name?: string };
type Employee = { id: number; employee_number: string; full_name?: string; position_title: string };
type Event = {
    id: number;
    action: string;
    previous_status?: string;
    new_status?: string;
    remarks?: string;
    created_at: string;
    actor: { name: string; employee?: { department?: Dept } };
    from_department?: Dept;
    to_department?: Dept;
};
type Tx = {
    id: number;
    reference_no: string;
    title: string;
    description?: string;
    transaction_type: string;
    action_required?: string | null;
    request_mode?: string;
    priority: string;
    status: string;
    created_at: string;
    received_at?: string;
    due_at?: string;
    completed_at?: string;
    origin_department: Dept;
    current_department: Dept;
    creator: { name: string };
    assigned_employee?: Employee | null;
    assignment_sequence?: number;
    assignment_acknowledged_at?: string | null;
    assignment_acknowledged_by?: { id: number; name: string } | null;
    is_assignment_acknowledged?: boolean;
    output_submitted_by_user_id?: number | null;
    output_submitted_by?: { id: number; name: string } | null;
    pending_alternate_validator?: boolean;
    events: Event[];
};
type Accountability = {
    dueState: 'on_track' | 'due_soon' | 'overdue' | 'completed' | 'no_deadline';
    timeInCurrentOffice: string;
    receivedAt?: string | null;
    dueAt?: string | null;
    completedAt?: string | null;
};
type Permissions = {
    canTransition: boolean;
    canMayorDecision: boolean;
    canAssign: boolean;
    canAcknowledge?: boolean;
    canClose: boolean;
    canSubmitOutput?: boolean;
    canReturnForRevision?: boolean;
    canRecordNote?: boolean;
    canRecommend?: boolean;
    canRecordReviewEntry?: boolean;
    canCancel?: boolean;
};
type ClosureStatus = {
    state: string;
    isOpen: boolean;
    isClosed: boolean;
    outputSubmitted: boolean;
    outputSubmittedBy?: string | null;
    validationPending: boolean;
    canCloseNow: boolean;
    headline: string;
    reason: string;
    nextActor: string;
    recommendedAction: string;
    blockCode?: string | null;
    overdueNote?: string | null;
    latestNote?: {
        action: string;
        remarks: string;
        actorName: string;
        createdAt?: string | null;
    } | null;
};
type ActionCapability = {
    allowed: boolean;
    requiresRemarks?: boolean;
    requiresTargetDepartment?: boolean;
    requiresAssignedEmployee?: boolean;
};
type AllowedActions = Record<string, ActionCapability>;
type LivePayload = {
    transaction: {
        status: string;
        request_mode?: string;
        current_department: Dept;
        assigned_employee?: Employee | null;
        assignment_sequence?: number;
        assignment_acknowledged_at?: string | null;
        assignment_acknowledged_by?: { id: number; name: string } | null;
        is_assignment_acknowledged?: boolean;
        output_submitted_by_user_id?: number | null;
        output_submitted_by?: { id: number; name: string } | null;
        pending_alternate_validator?: boolean;
        received_at?: string | null;
        due_at?: string | null;
        completed_at?: string | null;
    };
    accountability: Accountability;
    closureStatus?: ClosureStatus;
    permissions: Permissions;
    allowedActions?: AllowedActions;
    assignableEmployees: Employee[];
    events: Event[];
    drras?: DrrasPayload;
};
type WorkflowForm = {
    action: string;
    target_department_id: number | '';
    assigned_employee_id: number | '';
    expected_assignment_sequence?: number | '';
    remarks: string;
    evidence: File[];
};

const MARK_REVIEW_ELIGIBLE_STATES = ['submitted', 'returned', 'information_requested'];

export type LiveLifecycleState = 'checking' | 'current' | 'stale' | 'expired';

type EvidenceFetchResult =
    | { status: 'ok'; payload: EvidencePayload }
    | { status: 'expired' }
    | { status: 'error' };

type LiveFetchResult =
    | { status: 'ok'; payload: LivePayload }
    | { status: 'expired' }
    | { status: 'error' };

export type LiveEvidenceReconciler = {
    activate: () => void;
    reset: (transactionId: number, initialMaxEventId: number) => void;
    noteLatestEvent: (eventId: number) => void;
    reconcile: (transactionId: number) => Promise<void>;
    expire: () => void;
    dispose: () => void;
    getState: () => {
        latestEventId: number;
        syncedEventId: number;
        inFlight: boolean;
        expired: boolean;
    };
};

export type TransactionLiveLifecycle = {
    activate: () => void;
    reset: (transactionId: number, initialMaxEventId: number) => void;
    pollLive: (transactionId: number, externalSignal?: AbortSignal) => Promise<void>;
    expire: () => void;
    dispose: () => void;
    getState: () => {
        transactionId: number;
        latestEventId: number;
        syncedEventId: number;
        liveState: LiveLifecycleState;
        pollInFlight: boolean;
        evidenceInFlight: boolean;
        expired: boolean;
    };
};

export function createLiveEvidenceReconciler(options: {
    initialTransactionId: number;
    initialMaxEventId: number;
    fetchEvidence: (transactionId: number, signal: AbortSignal) => Promise<EvidenceFetchResult>;
    onApply: (payload: EvidencePayload) => void;
    onStale: () => void;
    onExpired: () => void;
    onSynced?: () => void;
}): LiveEvidenceReconciler {
    let activeTransactionId = options.initialTransactionId;
    let latestEventId = options.initialMaxEventId;
    let syncedEventId = options.initialMaxEventId;
    let inFlight = false;
    let expired = false;
    let disposed = false;
    let requestSeq = 0;
    let activeController: AbortController | null = null;

    const abortInFlight = () => {
        requestSeq += 1;
        activeController?.abort();
        activeController = null;
        inFlight = false;
    };

    const runSync = async (transactionId: number): Promise<void> => {
        if (disposed || expired || inFlight || transactionId !== activeTransactionId) {
            return;
        }
        if (latestEventId <= syncedEventId) {
            return;
        }

        const targetEventId = latestEventId;
        const seq = ++requestSeq;
        const controller = new AbortController();
        activeController = controller;
        inFlight = true;

        let succeeded = false;
        try {
            const result = await options.fetchEvidence(transactionId, controller.signal);
            if (disposed || expired || seq !== requestSeq || transactionId !== activeTransactionId) {
                return;
            }
            if (result.status === 'expired') {
                expired = true;
                abortInFlight();
                options.onExpired();
            } else if (result.status === 'ok') {
                syncedEventId = Math.max(syncedEventId, targetEventId);
                options.onApply(result.payload);
                succeeded = true;
                if (!expired && latestEventId <= syncedEventId) {
                    options.onSynced?.();
                }
            } else {
                options.onStale();
            }
        } catch (error) {
            if (
                disposed
                || expired
                || seq !== requestSeq
                || transactionId !== activeTransactionId
                || controller.signal.aborted
                || (error instanceof DOMException && error.name === 'AbortError')
            ) {
                return;
            }
            options.onStale();
        } finally {
            if (seq === requestSeq) {
                activeController = null;
                inFlight = false;
            }
        }

        // If newer events arrived while this refresh was in flight, immediately
        // catch up with one follow-up fetch; failed refreshes wait for the next
        // polling tick so transient errors back off naturally.
        if (succeeded && !disposed && !expired && transactionId === activeTransactionId && latestEventId > syncedEventId) {
            await runSync(transactionId);
        }
    };

    return {
        activate() {
            disposed = false;
        },
        reset(transactionId: number, initialMaxEventId: number) {
            abortInFlight();
            activeTransactionId = transactionId;
            latestEventId = initialMaxEventId;
            syncedEventId = initialMaxEventId;
            expired = false;
        },
        noteLatestEvent(eventId: number) {
            if (disposed || expired) {
                return;
            }
            if (eventId > latestEventId) {
                latestEventId = eventId;
            }
        },
        async reconcile(transactionId: number) {
            await runSync(transactionId);
        },
        expire() {
            if (expired) {
                abortInFlight();
                return;
            }
            expired = true;
            abortInFlight();
            options.onExpired();
        },
        dispose() {
            disposed = true;
            abortInFlight();
        },
        getState() {
            return { latestEventId, syncedEventId, inFlight, expired };
        },
    };
}

export function createTransactionLiveLifecycle(options: {
    initialTransactionId: number;
    initialMaxEventId: number;
    fetchLive: (transactionId: number, afterEventId: number, signal: AbortSignal) => Promise<LiveFetchResult>;
    fetchEvidence: (transactionId: number, signal: AbortSignal) => Promise<EvidenceFetchResult>;
    onApplyLive: (payload: LivePayload) => void;
    onApplyEvidence: (payload: EvidencePayload) => void;
    onLiveStateChange: (state: LiveLifecycleState) => void;
}): TransactionLiveLifecycle {
    let activeTransactionId = options.initialTransactionId;
    let latestEventId = options.initialMaxEventId;
    let liveState: LiveLifecycleState = 'checking';
    let epoch = 0;
    let pollSeq = 0;
    let pollInFlight = false;
    let disposed = false;
    let activePollController: AbortController | null = null;

    const abortPollInFlight = () => {
        pollSeq += 1;
        activePollController?.abort();
        activePollController = null;
        pollInFlight = false;
    };

    const isExpired = () => liveState === 'expired';

    const setNonExpiredStatus = (next: Exclude<LiveLifecycleState, 'expired'>) => {
        if (disposed || isExpired()) {
            return;
        }
        if (liveState !== next) {
            liveState = next;
            options.onLiveStateChange(next);
        }
    };

    const markExpired = () => {
        if (disposed) {
            return;
        }
        const wasExpired = isExpired();
        liveState = 'expired';
        abortPollInFlight();
        evidenceReconciler.expire();
        if (!wasExpired) {
            options.onLiveStateChange('expired');
        }
    };

    const evidenceReconciler = createLiveEvidenceReconciler({
        initialTransactionId: options.initialTransactionId,
        initialMaxEventId: options.initialMaxEventId,
        fetchEvidence: options.fetchEvidence,
        onApply: (payload) => {
            if (disposed || isExpired()) {
                return;
            }
            options.onApplyEvidence(payload);
        },
        onStale: () => setNonExpiredStatus('stale'),
        onExpired: () => markExpired(),
        onSynced: () => setNonExpiredStatus('current'),
    });

    return {
        activate() {
            disposed = false;
            evidenceReconciler.activate();
        },
        reset(transactionId: number, initialMaxEventId: number) {
            epoch += 1;
            abortPollInFlight();
            activeTransactionId = transactionId;
            latestEventId = initialMaxEventId;
            liveState = 'checking';
            evidenceReconciler.reset(transactionId, initialMaxEventId);
            options.onLiveStateChange('checking');
        },
        async pollLive(transactionId: number, externalSignal?: AbortSignal) {
            if (disposed || isExpired() || pollInFlight || transactionId !== activeTransactionId) {
                return;
            }

            const pollEpoch = epoch;
            const seq = ++pollSeq;
            const controller = new AbortController();
            const forwardAbort = () => controller.abort();
            if (externalSignal) {
                if (externalSignal.aborted) {
                    return;
                }
                externalSignal.addEventListener('abort', forwardAbort, { once: true });
            }

            activePollController = controller;
            pollInFlight = true;

            let result: LiveFetchResult;
            try {
                result = await options.fetchLive(transactionId, latestEventId, controller.signal);
            } catch (error) {
                if (
                    disposed
                    || pollEpoch !== epoch
                    || seq !== pollSeq
                    || isExpired()
                    || transactionId !== activeTransactionId
                    || controller.signal.aborted
                    || (error instanceof DOMException && error.name === 'AbortError')
                ) {
                    return;
                }
                setNonExpiredStatus('stale');
                return;
            } finally {
                externalSignal?.removeEventListener('abort', forwardAbort);
                if (seq === pollSeq) {
                    activePollController = null;
                    pollInFlight = false;
                }
            }

            if (
                disposed
                || pollEpoch !== epoch
                || seq !== pollSeq
                || isExpired()
                || transactionId !== activeTransactionId
            ) {
                return;
            }

            if (result.status === 'expired') {
                markExpired();
                return;
            }
            if (result.status === 'error') {
                setNonExpiredStatus('stale');
                return;
            }

            const payload = result.payload;
            if (payload.events.length > 0) {
                latestEventId = Math.max(latestEventId, ...payload.events.map((event) => event.id));
                evidenceReconciler.noteLatestEvent(latestEventId);
            }

            options.onApplyLive(payload);

            const evidenceState = evidenceReconciler.getState();
            if (evidenceState.latestEventId > evidenceState.syncedEventId) {
                void evidenceReconciler.reconcile(transactionId);
            } else {
                setNonExpiredStatus('current');
            }
        },
        expire() {
            markExpired();
        },
        dispose() {
            disposed = true;
            epoch += 1;
            abortPollInFlight();
            evidenceReconciler.dispose();
        },
        getState() {
            const evidenceState = evidenceReconciler.getState();
            return {
                transactionId: activeTransactionId,
                latestEventId,
                syncedEventId: evidenceState.syncedEventId,
                liveState,
                pollInFlight,
                evidenceInFlight: evidenceState.inFlight,
                expired: liveState === 'expired' || evidenceState.expired,
            };
        },
    };
}

function isValidLivePayload(value: unknown): value is LivePayload {
    if (!value || typeof value !== 'object') {
        return false;
    }
    const candidate = value as Partial<LivePayload>;
    return (
        Array.isArray(candidate.events)
        && Boolean(candidate.transaction)
        && Boolean(candidate.accountability)
        && Boolean(candidate.permissions)
        && Array.isArray(candidate.assignableEmployees)
    );
}

function isValidEvidencePayload(value: unknown): value is EvidencePayload {
    if (!value || typeof value !== 'object') {
        return false;
    }
    const candidate = value as Partial<EvidencePayload>;
    return Array.isArray(candidate.record) && Boolean(candidate.events) && typeof candidate.events === 'object';
}

export default function Show({
    transaction: initialTx,
    drras: initialDrras,
    departments,
    assignableEmployees: initialAssignableEmployees,
    accountability: initialAccountability,
    closureStatus: initialClosureStatus,
    transactionPermissions: initialPermissions,
    allowedActions: initialAllowedActions,
    evidence: initialEvidence,
    returnTo,
}: {
    transaction: Tx;
    drras?: DrrasPayload;
    departments: Dept[];
    assignableEmployees: Employee[];
    accountability: Accountability;
    closureStatus?: ClosureStatus;
    transactionPermissions: Permissions;
    allowedActions?: AllowedActions;
    evidence: EvidencePayload;
    returnTo: string;
}) {
    const [tx, setTx] = useState(initialTx);
    const [drrasState, setDrrasState] = useState<DrrasPayload | undefined>(initialDrras);
    const [assignableEmployees, setAssignableEmployees] = useState(initialAssignableEmployees);
    const [accountability, setAccountability] = useState(initialAccountability);
    const [closureStatus, setClosureStatus] = useState<ClosureStatus | undefined>(initialClosureStatus);
    const [permissions, setPermissions] = useState(initialPermissions);
    const [allowedActions, setAllowedActions] = useState<AllowedActions | undefined>(initialAllowedActions);
    const [evidenceState, setEvidenceState] = useState<EvidencePayload>(initialEvidence);
    const [confirmingCancel, setConfirmingCancel] = useState(false);
    const [liveState, setLiveState] = useState<LiveLifecycleState>('checking');
    const liveLifecycleRef = useRef<TransactionLiveLifecycle | null>(null);
    if (liveLifecycleRef.current === null) {
        const initialMaxEventId = initialTx.events.reduce((latest, event) => Math.max(latest, event.id), 0);
        liveLifecycleRef.current = createTransactionLiveLifecycle({
            initialTransactionId: initialTx.id,
            initialMaxEventId,
            fetchLive: async (transactionId, afterEventId, signal) => {
                const response = await fetch(`/transactions/${transactionId}/live?after_event_id=${afterEventId}`, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    signal,
                });
                if ([401, 403, 419].includes(response.status)) {
                    return { status: 'expired' };
                }
                if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) {
                    return { status: 'error' };
                }
                try {
                    const parsed: unknown = await response.json();
                    return isValidLivePayload(parsed) ? { status: 'ok', payload: parsed } : { status: 'error' };
                } catch {
                    return { status: 'error' };
                }
            },
            fetchEvidence: async (transactionId, signal) => {
                const res = await fetch(`/transactions/${transactionId}/evidence`, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    signal,
                });
                if ([401, 403, 419].includes(res.status)) {
                    return { status: 'expired' };
                }
                if (!res.ok || !res.headers.get('content-type')?.includes('application/json')) {
                    return { status: 'error' };
                }
                try {
                    const parsed: unknown = await res.json();
                    return isValidEvidencePayload(parsed) ? { status: 'ok', payload: parsed } : { status: 'error' };
                } catch {
                    return { status: 'error' };
                }
            },
            onApplyLive: (payload) => {
                setTx((current) => {
                    const knownEventIds = new Set(current.events.map((event) => event.id));
                    const newEvents = payload.events.filter((event) => !knownEventIds.has(event.id));

                    return {
                        ...current,
                        status: payload.transaction.status,
                        request_mode: payload.transaction.request_mode ?? current.request_mode,
                        current_department: payload.transaction.current_department,
                        assigned_employee: payload.transaction.assigned_employee,
                        assignment_sequence: payload.transaction.assignment_sequence ?? current.assignment_sequence,
                        assignment_acknowledged_at: payload.transaction.assignment_acknowledged_at ?? null,
                        assignment_acknowledged_by: payload.transaction.assignment_acknowledged_by ?? null,
                        is_assignment_acknowledged: payload.transaction.is_assignment_acknowledged ?? false,
                        output_submitted_by_user_id: payload.transaction.output_submitted_by_user_id ?? null,
                        output_submitted_by: payload.transaction.output_submitted_by ?? null,
                        pending_alternate_validator: payload.transaction.pending_alternate_validator ?? false,
                        received_at: payload.transaction.received_at ?? undefined,
                        due_at: payload.transaction.due_at ?? undefined,
                        completed_at: payload.transaction.completed_at ?? undefined,
                        events: [...current.events, ...newEvents],
                    };
                });
                setAssignableEmployees(payload.assignableEmployees);
                setAccountability(payload.accountability);
                if (payload.closureStatus) {
                    setClosureStatus(payload.closureStatus);
                }
                setPermissions(payload.permissions);
                if (payload.allowedActions) {
                    setAllowedActions(payload.allowedActions);
                }
                if (payload.drras) {
                    setDrrasState(payload.drras);
                }
            },
            onApplyEvidence: (nextEvidence) => setEvidenceState(nextEvidence),
            onLiveStateChange: (nextState) => setLiveState(nextState),
        });
    }
    const form = useForm<WorkflowForm>({
        action: 'mark_review',
        target_department_id: '',
        assigned_employee_id: initialTx.assigned_employee?.id ?? '',
        remarks: '',
        evidence: [],
    });

    useEffect(() => {
        const initialMaxEventId = initialTx.events.reduce((latest, event) => Math.max(latest, event.id), 0);
        setTx(initialTx);
        setDrrasState(initialDrras);
        setAssignableEmployees(initialAssignableEmployees);
        setAccountability(initialAccountability);
        setClosureStatus(initialClosureStatus);
        setPermissions(initialPermissions);
        setAllowedActions(initialAllowedActions);
        setEvidenceState(initialEvidence);
        setConfirmingCancel(false);
        liveLifecycleRef.current?.reset(initialTx.id, initialMaxEventId);
    }, [initialTx, initialDrras, initialAssignableEmployees, initialAccountability, initialClosureStatus, initialPermissions, initialAllowedActions, initialEvidence]);

    useEffect(() => {
        liveLifecycleRef.current?.activate();
        return () => {
            liveLifecycleRef.current?.dispose();
        };
    }, []);

    useVisiblePolling(
        async (signal) => {
            await liveLifecycleRef.current?.pollLive(tx.id, signal);
        },
        4000,
        !form.processing && liveState !== 'expired',
        () => setLiveState((current) => (current === 'expired' ? 'expired' : 'stale')),
    );

    useEffect(() => {
        form.setData('assigned_employee_id', tx.assigned_employee?.id ?? '');
    }, [tx.assigned_employee?.id]);

    const transition = (action: string) => {
        if (liveState === 'expired' || liveLifecycleRef.current?.getState().expired) {
            return;
        }
        form.transform((data) => ({
            ...data,
            action,
            ...(action === 'acknowledge' || action === 'assign'
                ? { expected_assignment_sequence: tx.assignment_sequence ?? 0 }
                : {}),
        }));
        form.post(`/transactions/${tx.id}/transition`, {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => form.reset('remarks', 'evidence'),
        });
    };

    const isIntraOfficeDirect = tx.request_mode === 'intra_office_direct';

    const canAcknowledge = allowedActions?.acknowledge
        ? allowedActions.acknowledge.allowed
        : Boolean(permissions.canAcknowledge);

    const canMarkReview = allowedActions?.mark_review
        ? allowedActions.mark_review.allowed
        : permissions.canTransition && MARK_REVIEW_ELIGIBLE_STATES.includes(tx.status);

    const canSendToMayor = allowedActions?.send_to_mayor
        ? allowedActions.send_to_mayor.allowed
        : !isIntraOfficeDirect && permissions.canTransition && tx.status === 'for_review';

    const canRequestInformation = allowedActions?.request_information
        ? allowedActions.request_information.allowed
        : !isIntraOfficeDirect && (permissions.canTransition || permissions.canMayorDecision) && !['approved', 'disapproved', 'closed'].includes(tx.status);

    const canReturnOrigin = allowedActions?.return_origin
        ? allowedActions.return_origin.allowed
        : !isIntraOfficeDirect && permissions.canTransition;

    const canForward = allowedActions?.forward
        ? allowedActions.forward.allowed
        : !isIntraOfficeDirect && permissions.canTransition;

    const canSubmitOutput = allowedActions?.submit_output
        ? allowedActions.submit_output.allowed
        : Boolean(permissions.canSubmitOutput) && tx.status === 'for_review';

    const canReturnForRevision = allowedActions?.return_for_revision
        ? allowedActions.return_for_revision.allowed
        : Boolean(permissions.canReturnForRevision) && tx.status === 'for_acceptance';

    const canRecordNote = allowedActions?.record_note
        ? allowedActions.record_note.allowed
        : Boolean(permissions.canRecordNote);

    const canRecommend = allowedActions?.recommend
        ? allowedActions.recommend.allowed
        : Boolean(permissions.canRecommend);

    const canRecordReviewEntry = Boolean(permissions.canRecordReviewEntry);

    const canCancel = allowedActions?.cancel
        ? allowedActions.cancel.allowed
        : Boolean(permissions.canCancel);

    const liveLifecycleActive: boolean = liveState !== 'expired';
    const hasWorkflowActions =
        permissions.canTransition
        || permissions.canMayorDecision
        || permissions.canClose
        || canSubmitOutput
        || canReturnForRevision
        || permissions.canAssign
        || canAcknowledge
        || canRecordNote
        || canRecommend
        || canCancel;

    const originName = tx.origin_department.short_name || tx.origin_department.name;
    const currentOfficeName = tx.current_department.short_name || tx.current_department.name;
    const seenEventDocIds = new Set(evidenceState.record.map((item) => item.publicId));
    const workflowEventEvidence = tx.events.flatMap((event) =>
        (evidenceState.events[String(event.id)] ?? []).filter((item) => {
            if (seenEventDocIds.has(item.publicId)) return false;
            seenEventDocIds.add(item.publicId);
            return true;
        }),
    );
    const liveStatusLabel = liveState === 'current'
        ? 'Updates current'
        : liveState === 'expired'
            ? 'Session expired — sign in again'
            : liveState === 'stale'
                ? 'Updates unavailable — last known state'
                : 'Checking updates…';

    return (
        <AppLayout title={`${tx.reference_no} — Work Request`}>
            {drrasState && (
                <DrrasSlipPrintView
                    drras={drrasState}
                    isTerminal={Boolean(closureStatus?.isClosed)}
                />
            )}
            <div className="drras-screen-only civic-page mx-auto max-w-[1440px] space-y-4 px-4 py-4 sm:px-6">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <nav aria-label="Breadcrumb" className="flex flex-wrap items-center gap-1.5 text-sm">
                        <Link href={returnTo} className="inline-flex min-h-9 items-center gap-1.5 font-semibold text-[var(--brand-ink)] hover:underline">
                            <ArrowLeft size={15} aria-hidden="true" />
                            <span>Back to Work Requests</span>
                        </Link>
                        <ChevronRight size={14} aria-hidden="true" className="text-[var(--ink-tertiary)]" />
                        <span aria-current="page" className="font-mono text-xs font-bold text-[var(--ink-primary)]">
                            {tx.reference_no}
                        </span>
                    </nav>
                    <div className="flex flex-wrap items-center gap-2">
                        {drrasState && (
                            <button
                                type="button"
                                onClick={() => window.print()}
                                className="municipal-secondary-button"
                            >
                                <Printer size={14} aria-hidden="true" />
                                <span>Print DRRAS / Save PDF</span>
                            </button>
                        )}
                        <div
                            role="status"
                            className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-semibold ${
                                liveState === 'current'
                                    ? 'border-[var(--status-ok-border)] bg-[var(--status-ok-bg)] text-[var(--status-ok-fg)]'
                                    : 'border-[var(--status-warn-border)] bg-[var(--status-warn-bg)] text-[var(--status-warn-fg)]'
                            }`}
                        >
                            <Radio size={13} aria-hidden="true" />
                            <span>{liveStatusLabel}</span>
                        </div>
                    </div>
                </div>

                {drrasState ? (
                    <DrrasIdentificationCard
                        drras={drrasState}
                        status={tx.status}
                        dueState={accountability.dueState}
                        requestMode={tx.request_mode}
                        timeInCurrentOffice={accountability.timeInCurrentOffice}
                        isAssignmentAcknowledged={tx.is_assignment_acknowledged}
                        assignmentAcknowledgedAt={tx.assignment_acknowledged_at}
                    />
                ) : (
                <section className="tcds-card p-4 sm:p-5">
                    <div className="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                        <div className="min-w-0">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="font-mono text-xs font-bold uppercase tracking-wider text-[var(--brand-ink)]">
                                    {tx.reference_no}
                                </span>
                                <span className="text-xs text-[var(--ink-secondary)]">· {humanizeSlug(tx.transaction_type)}</span>
                                {tx.action_required && (
                                    <span className="rounded-full border border-[var(--border-default)] bg-[var(--surface-recessed)] px-2 py-0.5 text-[11px] font-semibold text-[var(--ink-secondary)]">
                                        {tx.action_required}
                                    </span>
                                )}
                                {isIntraOfficeDirect && (
                                    <span className="rounded-full border border-[var(--border-default)] bg-[var(--brand-soft)] px-2 py-0.5 text-[11px] font-semibold text-[var(--brand-ink)]">
                                        Same-Office Request
                                    </span>
                                )}
                            </div>
                            <h1 className="mt-1 text-xl font-extrabold leading-snug tracking-tight text-[var(--ink-primary)] sm:text-2xl">
                                {tx.title}
                            </h1>
                            <p className="mt-1.5 max-w-4xl text-sm leading-6 text-[var(--ink-secondary)]">
                                {tx.description || 'No additional description.'}
                            </p>
                        </div>
                        <div className="flex shrink-0 flex-wrap items-center gap-1.5">
                            <StatusBadge tone={toneForWorkState(tx.status)}>{humanizeSlug(tx.status)}</StatusBadge>
                            <StatusBadge tone={toneForWorkState(tx.priority)}>{humanizeSlug(tx.priority)}</StatusBadge>
                            <StatusBadge tone={toneForWorkState(accountability.dueState)}>{humanizeSlug(accountability.dueState)}</StatusBadge>
                        </div>
                    </div>

                    <dl className="mt-4 grid grid-cols-2 gap-x-4 gap-y-2.5 border-t border-[var(--border-default)] pt-3.5 text-sm sm:grid-cols-3 lg:grid-cols-5">
                        <div className="min-w-0">
                            <dt className="text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">Origin</dt>
                            <dd className="mt-0.5 truncate font-semibold text-[var(--ink-primary)]">{originName}</dd>
                        </div>
                        <div className="min-w-0">
                            <dt className="text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">Current Office</dt>
                            <dd className="mt-0.5 truncate font-semibold text-[var(--brand-ink)]">{currentOfficeName}</dd>
                        </div>
                        <div className="min-w-0">
                            <dt className="text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">Responsible Officer</dt>
                            <dd className="mt-0.5 truncate font-semibold text-[var(--ink-primary)]">
                                {tx.assigned_employee?.full_name || 'Unassigned'}
                            </dd>
                            {tx.assigned_employee && (tx.is_assignment_acknowledged || !['closed', 'approved', 'disapproved'].includes(tx.status)) && (
                                <dd className="mt-0.5 text-xs text-[var(--ink-secondary)]">
                                    {tx.is_assignment_acknowledged
                                        ? `Acknowledged${tx.assignment_acknowledged_at ? ` · ${formatDateTimePH(tx.assignment_acknowledged_at)}` : ''}`
                                        : 'Awaiting acknowledgment'}
                                </dd>
                            )}
                        </div>
                        <div className="min-w-0">
                            <dt className="text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">Due</dt>
                            <dd className="mt-0.5 whitespace-nowrap font-semibold text-[var(--ink-primary)]">
                                {accountability.dueAt ? formatDatePH(accountability.dueAt) : 'Not indicated'}
                            </dd>
                        </div>
                        <div className="min-w-0">
                            <dt className="text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">Time in Office</dt>
                            <dd className="mt-0.5 whitespace-nowrap font-semibold text-[var(--ink-primary)]">{accountability.timeInCurrentOffice}</dd>
                        </div>
                    </dl>
                </section>
                )}

                <div className="grid gap-4 lg:grid-cols-[minmax(0,1.4fr)_290px] xl:grid-cols-[minmax(0,1.45fr)_320px] lg:items-start">
                    <div className="min-w-0 space-y-4">
                        {closureStatus && (
                            <section
                                aria-label="Status and closure guidance"
                                data-closure-status-panel="true"
                                data-closure-state={closureStatus.state}
                                className={`tcds-card border-l-4 p-4 sm:p-5 ${
                                    closureStatus.isClosed
                                        ? closureStatus.state === 'cancelled' || closureStatus.state === 'disapproved'
                                            ? 'border-l-[var(--status-danger-border)]'
                                            : 'border-l-[var(--status-ok-border)]'
                                        : closureStatus.canCloseNow
                                            ? 'border-l-[var(--status-ok-border)]'
                                            : closureStatus.state === 'blocked'
                                                ? 'border-l-[var(--status-warn-border)]'
                                                : 'border-l-[var(--brand-primary)]'
                                }`}
                            >
                                <div className="flex flex-wrap items-start justify-between gap-2">
                                    <div className="flex items-center gap-2">
                                        {closureStatus.state === 'blocked' ? (
                                            <AlertTriangle size={16} aria-hidden="true" className="shrink-0 text-[var(--status-warn-fg)]" />
                                        ) : closureStatus.isClosed || closureStatus.canCloseNow ? (
                                            <CheckCircle2 size={16} aria-hidden="true" className="shrink-0 text-[var(--status-ok-fg)]" />
                                        ) : (
                                            <Info size={16} aria-hidden="true" className="shrink-0 text-[var(--brand-ink)]" />
                                        )}
                                        <h2 className="text-sm font-bold text-[var(--ink-primary)]">{closureStatus.headline}</h2>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <StatusBadge tone={closureStatus.isClosed ? (closureStatus.state === 'cancelled' || closureStatus.state === 'disapproved' ? 'danger' : 'ok') : 'info'}>
                                            {closureStatus.isClosed ? 'Finalized' : 'Open'}
                                        </StatusBadge>
                                        {closureStatus.outputSubmitted && !closureStatus.isClosed && (
                                            <StatusBadge tone="ok">Output Submitted</StatusBadge>
                                        )}
                                        {closureStatus.validationPending && !closureStatus.isClosed && (
                                            <StatusBadge tone="warn">Validation Pending</StatusBadge>
                                        )}
                                    </div>
                                </div>
                                <p className="mt-1.5 text-sm leading-6 text-[var(--ink-secondary)]">
                                    {closureStatus.reason}
                                </p>
                                <dl className="mt-3 grid gap-2 rounded-lg bg-[var(--surface-recessed)] p-3 text-xs sm:grid-cols-2">
                                    <div>
                                        <dt className="font-bold uppercase tracking-wide text-[var(--ink-secondary)]">Who acts next</dt>
                                        <dd className="mt-0.5 font-semibold text-[var(--ink-primary)]">{closureStatus.nextActor}</dd>
                                    </div>
                                    <div>
                                        <dt className="font-bold uppercase tracking-wide text-[var(--ink-secondary)]">Next step</dt>
                                        <dd className="mt-0.5 text-[var(--ink-primary)]">{closureStatus.recommendedAction}</dd>
                                    </div>
                                </dl>
                                {closureStatus.overdueNote && (
                                    <p className="mt-2.5 rounded-lg border border-[var(--status-warn-border)] bg-[var(--status-warn-bg)] px-3 py-2 text-xs font-medium text-[var(--status-warn-fg)]">
                                        {closureStatus.overdueNote}
                                    </p>
                                )}
                                {closureStatus.latestNote && (
                                    <div className="mt-2.5 rounded-lg border border-[var(--border-default)] bg-[var(--surface-card)] px-3 py-2 text-xs">
                                        <span className="font-bold text-[var(--ink-primary)]">
                                            Latest note ({humanizeSlug(closureStatus.latestNote.action)} by {closureStatus.latestNote.actorName}):
                                        </span>{' '}
                                        <span className="text-[var(--ink-secondary)]">{closureStatus.latestNote.remarks}</span>
                                    </div>
                                )}
                            </section>
                        )}
                        {tx.status === 'for_acceptance' && tx.pending_alternate_validator && (
                            <section
                                role="status"
                                data-validation-state="pending-alternate-validator"
                                className="tcds-card border-l-4 border-l-[var(--status-warn-border)] p-4 sm:p-5"
                            >
                                <div className="text-sm font-bold text-[var(--status-warn-fg)]">
                                    Awaiting independent validation
                                </div>
                                <p className="mt-1 text-sm text-[var(--ink-secondary)]">
                                    The output submitter cannot self-approve this work request. No other eligible non-submitting validator is currently designated in {originName}. Designate an eligible alternate validator in Work Requests to complete validation safely.
                                </p>
                            </section>
                        )}
                        {hasWorkflowActions && !liveLifecycleActive && (
                            <section
                                role="alert"
                                data-lifecycle-state="expired"
                                className="tcds-card border-l-4 border-l-[var(--status-warn-border)] p-4 sm:p-5"
                            >
                                <div className="flex items-center gap-2 text-sm font-bold text-[var(--status-warn-fg)]">
                                    <Radio size={16} aria-hidden="true" />
                                    <span>Session expired — sign in again</span>
                                </div>
                                <p className="mt-1.5 text-sm text-[var(--ink-secondary)]">
                                    Live updates and workflow actions are paused until your authenticated session is restored.
                                </p>
                            </section>
                        )}
                        {hasWorkflowActions && liveLifecycleActive && (
                            <section className="tcds-card border-l-4 border-l-[var(--brand-primary)] p-4 sm:p-5">
                                <div className="flex items-center gap-2 text-sm font-bold text-[var(--ink-primary)]">
                                    <Send size={16} aria-hidden="true" className="text-[var(--brand-ink)]" />
                                    <span>{tx.status === 'for_acceptance' ? 'Originating-office validation' : 'Workflow actions'}</span>
                                </div>
                                <textarea
                                    value={form.data.remarks}
                                    onChange={(e) => form.setData('remarks', e.target.value)}
                                    rows={2}
                                    className="tcds-input mt-3 min-h-20 resize-y"
                                    aria-label={
                                        tx.status === 'for_acceptance'
                                            ? 'Acceptance outcome or revision reason'
                                            : permissions.canClose
                                                ? 'Completion outcome or routing remarks'
                                                : canSubmitOutput
                                                    ? 'Completed output summary or routing remarks'
                                                    : 'Review note / routing remarks'
                                    }
                                    placeholder={
                                        tx.status === 'for_acceptance'
                                            ? 'Enter acceptance outcome to close or reason to return for revision'
                                            : permissions.canClose
                                                ? 'Completion outcome required to close'
                                                : canSubmitOutput
                                                    ? 'Completed output summary required to submit for acceptance'
                                                    : 'Review note / routing remarks'
                                    }
                                />
                                {(form.errors.remarks || form.errors.action) && (
                                    <p role="alert" className="mt-2 text-sm font-semibold text-[var(--status-danger-fg)]">
                                        {form.errors.remarks || form.errors.action}
                                    </p>
                                )}

                                {(permissions.canClose || canSubmitOutput || canRecordNote || canCancel) && !form.data.remarks.trim() && (
                                    <p className="mt-1.5 text-xs text-[var(--ink-secondary)]">
                                        {permissions.canClose
                                            ? 'Enter a completion or closure outcome above to enable closing this Work Request.'
                                            : canSubmitOutput
                                                ? 'Enter a brief summary of your completed work above before submitting output.'
                                                : 'Enter a status update, hold explanation, or cancellation reason above.'}
                                    </p>
                                )}

                                {canAcknowledge && liveState !== 'expired' && (
                                    <div className="mt-3">
                                        <button
                                            type="button"
                                            disabled={form.processing}
                                            onClick={() => transition('acknowledge')}
                                            className="municipal-primary-button disabled:opacity-50"
                                        >
                                            <CheckCircle2 size={15} aria-hidden="true" />
                                            <span>Acknowledge Assignment</span>
                                        </button>
                                    </div>
                                )}

                                {permissions.canClose && tx.status === 'for_review' && liveState !== 'expired' && (
                                    <div className="mt-3">
                                        <button
                                            type="button"
                                            disabled={form.processing || !form.data.remarks.trim()}
                                            onClick={() => transition('close')}
                                            className="municipal-primary-button disabled:opacity-50"
                                        >
                                            <CheckCircle2 size={15} aria-hidden="true" />
                                            <span>Close Work Request</span>
                                        </button>
                                    </div>
                                )}

                                {canSubmitOutput && tx.status === 'for_review' && liveState !== 'expired' && (
                                    <div className="mt-3">
                                        <button
                                            type="button"
                                            disabled={form.processing || !form.data.remarks.trim()}
                                            onClick={() => transition('submit_output')}
                                            className="municipal-primary-button disabled:opacity-50"
                                        >
                                            <CheckCircle2 size={15} aria-hidden="true" />
                                            <span>Submit Completed Output</span>
                                        </button>
                                    </div>
                                )}

                                {(permissions.canClose || canReturnForRevision) && tx.status === 'for_acceptance' && liveState !== 'expired' && (
                                    <div className="mt-3 flex flex-wrap gap-2">
                                        {permissions.canClose && (
                                            <button
                                                type="button"
                                                disabled={form.processing || !form.data.remarks.trim()}
                                                onClick={() => transition('close')}
                                                className="municipal-primary-button disabled:opacity-50"
                                            >
                                                <CheckCircle2 size={15} aria-hidden="true" />
                                                <span>Accept &amp; Close Work Request</span>
                                            </button>
                                        )}
                                        {canReturnForRevision && (
                                            <button
                                                type="button"
                                                disabled={form.processing || !form.data.remarks.trim()}
                                                onClick={() => transition('return_for_revision')}
                                                className="municipal-secondary-button disabled:opacity-50"
                                            >
                                                <RotateCcw size={14} aria-hidden="true" />
                                                <span>Return for Revision</span>
                                            </button>
                                        )}
                                    </div>
                                )}

                                <div className="mt-3">
                                    <EvidenceFields
                                        files={form.data.evidence}
                                        onChange={(files) => form.setData('evidence', files)}
                                        errors={form.errors as Record<string, string | undefined>}
                                        disabled={form.processing}
                                        label="Evidence for this workflow action"
                                    />
                                </div>

                                {permissions.canAssign && (
                                    <div className="mt-3 rounded-lg border border-[var(--border-default)] bg-[var(--surface-recessed)] p-3">
                                        <label htmlFor="wr-responsible-employee" className="flex items-center gap-1.5 text-xs font-bold text-[var(--ink-primary)]">
                                            <UserRoundCheck size={14} aria-hidden="true" />
                                            <span>Assign responsible employee</span>
                                        </label>
                                        <div className="mt-2 flex gap-2">
                                            <select
                                                id="wr-responsible-employee"
                                                value={form.data.assigned_employee_id}
                                                onChange={(e) => form.setData('assigned_employee_id', e.target.value ? Number(e.target.value) : '')}
                                                className="tcds-input min-w-0 flex-1"
                                            >
                                                <option value="">Choose employee…</option>
                                                {assignableEmployees.map((employee) => (
                                                    <option key={employee.id} value={employee.id}>
                                                        {employee.full_name || employee.employee_number} · {employee.position_title}
                                                    </option>
                                                ))}
                                            </select>
                                            <button
                                                type="button"
                                                disabled={!form.data.assigned_employee_id || form.processing}
                                                onClick={() => transition('assign')}
                                                className="municipal-primary-button disabled:opacity-40"
                                            >
                                                Assign
                                            </button>
                                        </div>
                                    </div>
                                )}

                                {permissions.canTransition && (
                                    <div className="mt-3 flex flex-wrap gap-2">
                                        {canMarkReview && (
                                            <button type="button" disabled={form.processing} onClick={() => transition('mark_review')} className="municipal-secondary-button">
                                                <Clock3 size={14} aria-hidden="true" />
                                                <span>Mark for Review</span>
                                            </button>
                                        )}
                                        {canSendToMayor && (
                                            <button type="button" disabled={form.processing} onClick={() => transition('send_to_mayor')} className="municipal-primary-button">
                                                <span>Send to Mayor&apos;s Office</span>
                                            </button>
                                        )}
                                        {canRequestInformation && !permissions.canMayorDecision && (
                                            <button type="button" disabled={form.processing} onClick={() => transition('request_information')} className="municipal-secondary-button">
                                                <HelpCircle size={14} aria-hidden="true" />
                                                <span>Request Information</span>
                                            </button>
                                        )}
                                        {canReturnOrigin && (
                                            <button type="button" disabled={form.processing} onClick={() => transition('return_origin')} className="municipal-secondary-button">
                                                <RotateCcw size={14} aria-hidden="true" />
                                                <span>Return to Origin</span>
                                            </button>
                                        )}
                                        {canForward && (
                                            <div className="flex min-w-0 basis-full gap-2 sm:min-w-[260px] sm:flex-1 sm:basis-auto">
                                                <select
                                                    aria-label="Forward to department"
                                                    value={form.data.target_department_id}
                                                    onChange={(e) => form.setData('target_department_id', e.target.value ? Number(e.target.value) : '')}
                                                    className="tcds-input min-w-0 flex-1"
                                                >
                                                    <option value="">Forward to department…</option>
                                                    {departments
                                                        .filter((d) => d.id !== tx.current_department.id)
                                                        .map((d) => (
                                                            <option key={d.id} value={d.id}>{d.name}</option>
                                                        ))}
                                                </select>
                                                <button
                                                    type="button"
                                                    disabled={!form.data.target_department_id || form.processing}
                                                    onClick={() => transition('forward')}
                                                    className="municipal-secondary-button disabled:opacity-40"
                                                >
                                                    Forward
                                                </button>
                                            </div>
                                        )}
                                    </div>
                                )}

                                {permissions.canMayorDecision && (
                                    <div className="mt-3 flex flex-wrap gap-2 border-t border-[var(--border-default)] pt-3">
                                        <button type="button" disabled={form.processing} onClick={() => transition('approve')} className="municipal-primary-button">
                                            <CheckCircle2 size={14} aria-hidden="true" />
                                            <span>Approve</span>
                                        </button>
                                        <button
                                            type="button"
                                            disabled={form.processing}
                                            onClick={() => transition('disapprove')}
                                            className="inline-flex min-h-11 items-center gap-1.5 rounded-lg bg-[var(--status-danger-bar)] px-4 text-sm font-semibold text-white hover:opacity-90 disabled:opacity-50"
                                        >
                                            Disapprove
                                        </button>
                                        <button type="button" disabled={form.processing} onClick={() => transition('request_information')} className="municipal-secondary-button">
                                            Request Information
                                        </button>
                                    </div>
                                )}

                                {(canRecordNote || canRecommend || canCancel) && (
                                    <div className="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-[var(--border-default)] pt-3">
                                        <div className="flex flex-wrap items-center gap-2">
                                            {canRecommend && (
                                                <button
                                                    type="button"
                                                    disabled={form.processing || !form.data.remarks.trim()}
                                                    onClick={() => transition('recommend')}
                                                    className="municipal-secondary-button disabled:opacity-50"
                                                >
                                                    <Award size={14} aria-hidden="true" />
                                                    <span>Record Recommendation / Endorsement</span>
                                                </button>
                                            )}
                                            {canRecordNote && (
                                                <button
                                                    type="button"
                                                    disabled={form.processing || !form.data.remarks.trim()}
                                                    onClick={() => transition('record_note')}
                                                    className="municipal-secondary-button disabled:opacity-50"
                                                >
                                                    <MessageSquarePlus size={14} aria-hidden="true" />
                                                    <span>Record Status / Hold Note</span>
                                                </button>
                                            )}
                                        </div>
                                        {canCancel && (
                                            <div className="flex flex-wrap items-center gap-2">
                                                {!confirmingCancel ? (
                                                    <button
                                                        type="button"
                                                        disabled={form.processing}
                                                        onClick={() => setConfirmingCancel(true)}
                                                        className="inline-flex min-h-10 items-center gap-1.5 rounded-lg border border-[var(--status-danger-border)] bg-[var(--status-danger-bg)] px-3 text-xs font-semibold text-[var(--status-danger-fg)] hover:opacity-90 disabled:opacity-50"
                                                    >
                                                        <XCircle size={14} aria-hidden="true" />
                                                        <span>Withdraw / Cancel Request</span>
                                                    </button>
                                                ) : (
                                                    <>
                                                        <button
                                                            type="button"
                                                            disabled={form.processing || !form.data.remarks.trim()}
                                                            onClick={() => {
                                                                setConfirmingCancel(false);
                                                                transition('cancel');
                                                            }}
                                                            className="inline-flex min-h-10 items-center gap-1.5 rounded-lg bg-[var(--status-danger-bar)] px-3 text-xs font-semibold text-white hover:opacity-90 disabled:opacity-50"
                                                        >
                                                            <XCircle size={14} aria-hidden="true" />
                                                            <span>Confirm Cancellation</span>
                                                        </button>
                                                        <button
                                                            type="button"
                                                            disabled={form.processing}
                                                            onClick={() => setConfirmingCancel(false)}
                                                            className="municipal-secondary-button"
                                                        >
                                                            Keep Open
                                                        </button>
                                                    </>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                )}
                            </section>
                        )}

                        {drrasState ? (
                            <>
                                <DrrasRoutingTable drras={drrasState} />
                                <DrrasTechnicalReviewPanel
                                    transactionId={tx.id}
                                    drras={drrasState}
                                    canRecordReviewEntry={canRecordReviewEntry && liveLifecycleActive}
                                    returnTo={returnTo}
                                />
                                <DrrasDispositionCard drras={drrasState} />
                            </>
                        ) : (
                        <section className="tcds-card overflow-hidden" aria-labelledby="routing-history-heading">
                            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--border-default)] bg-[var(--surface-recessed)] px-4 py-3 sm:px-5">
                                <div>
                                    <h2 id="routing-history-heading" className="text-sm font-bold text-[var(--ink-primary)]">
                                        Routing history
                                    </h2>
                                    <p className="text-xs text-[var(--ink-secondary)]">
                                        Append-only workflow evidence · updates automatically
                                    </p>
                                </div>
                                <span className="text-xs font-semibold text-[var(--ink-secondary)]">
                                    {tx.events.length} {tx.events.length === 1 ? 'event' : 'events'}
                                </span>
                            </div>

                            <div className="divide-y divide-[var(--border-default)]">
                                {tx.events.map((event) => (
                                    <div key={event.id} className="grid gap-2.5 px-4 py-3.5 sm:px-5 md:grid-cols-[28px_minmax(0,1fr)_auto]">
                                        <div className="flex h-7 w-7 items-center justify-center rounded-full bg-[var(--brand-soft)] text-[var(--brand-ink)]">
                                            <Clock3 size={14} aria-hidden="true" />
                                        </div>
                                        <div className="min-w-0">
                                            <div className="text-sm font-semibold text-[var(--ink-primary)]">
                                                {humanizeSlug(event.action)}
                                            </div>
                                            <div className="mt-0.5 text-xs text-[var(--ink-secondary)]">
                                                {event.from_department?.short_name || event.from_department?.name || 'Origin'} →{' '}
                                                {event.to_department?.short_name || event.to_department?.name || currentOfficeName}
                                                {' · '}By {event.actor.name}
                                            </div>
                                            {event.remarks && (
                                                <div className="mt-2 rounded-lg border border-[var(--border-default)] bg-[var(--surface-recessed)] px-3 py-1.5 text-xs leading-5 text-[var(--ink-secondary)]">
                                                    {event.remarks}
                                                </div>
                                            )}
                                            <EvidenceList items={evidenceState.events[String(event.id)] ?? []} compact />
                                        </div>
                                        <time
                                            dateTime={event.created_at}
                                            className="whitespace-nowrap text-xs font-medium text-[var(--ink-secondary)] md:text-right"
                                        >
                                            {formatDateTimePH(event.created_at)}
                                        </time>
                                    </div>
                                ))}
                            </div>
                        </section>
                        )}
                    </div>

                    <aside className="space-y-4">
                        <section className="tcds-card p-4">
                            <div className="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-[var(--brand-ink)]">
                                <CalendarClock size={14} aria-hidden="true" />
                                <span>Filing &amp; Accountability</span>
                            </div>
                            <dl className="mt-3 divide-y divide-[var(--border-default)] text-xs">
                                <div className="flex items-start justify-between gap-3 py-2 first:pt-0">
                                    <dt className="font-semibold text-[var(--ink-secondary)]">Received</dt>
                                    <dd className="text-right font-semibold text-[var(--ink-primary)]">
                                        {accountability.receivedAt ? formatDateTimePH(accountability.receivedAt) : 'Not recorded'}
                                    </dd>
                                </div>
                                <div className="flex items-start justify-between gap-3 py-2">
                                    <dt className="font-semibold text-[var(--ink-secondary)]">Created by</dt>
                                    <dd className="text-right font-semibold text-[var(--ink-primary)]">{tx.creator.name}</dd>
                                </div>
                                <div className="flex items-start justify-between gap-3 py-2">
                                    <dt className="font-semibold text-[var(--ink-secondary)]">Origin office</dt>
                                    <dd className="text-right font-semibold text-[var(--ink-primary)]">{tx.origin_department.name}</dd>
                                </div>
                                {accountability.completedAt && (
                                    <div className="flex items-start justify-between gap-3 py-2 last:pb-0">
                                        <dt className="font-semibold text-[var(--ink-secondary)]">Completed</dt>
                                        <dd className="text-right font-semibold text-[var(--status-ok-fg)]">
                                            {formatDateTimePH(accountability.completedAt)}
                                        </dd>
                                    </div>
                                )}
                            </dl>
                        </section>

                        <section className="tcds-card p-4">
                            <div className="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-[var(--brand-ink)]">
                                <FileText size={14} aria-hidden="true" />
                                <span>Transaction evidence</span>
                            </div>
                            <div className="mt-3 space-y-3">
                                {evidenceState.record.length === 0 && workflowEventEvidence.length === 0 ? (
                                    <EvidenceList items={[]} emptyLabel="No supporting files attached to this request." />
                                ) : (
                                    <>
                                        {evidenceState.record.length > 0 && <EvidenceList items={evidenceState.record} />}
                                        {workflowEventEvidence.length > 0 && (
                                            <div className={evidenceState.record.length > 0 ? 'border-t border-[var(--border-default)] pt-3' : ''}>
                                                <div className="mb-1.5 text-xs font-semibold text-[var(--ink-secondary)]">
                                                    Workflow &amp; completion evidence
                                                </div>
                                                <EvidenceList items={workflowEventEvidence} compact />
                                            </div>
                                        )}
                                    </>
                                )}
                            </div>
                        </section>

                        <RelatedWorkPanel
                            title="Related records and work"
                            items={[
                                {
                                    label: `Find ${tx.reference_no} in Records`,
                                    detail: 'Open the authorized municipal record search with this reference applied.',
                                    href: `/records?search=${encodeURIComponent(tx.reference_no)}`,
                                    meta: 'Records',
                                },
                                {
                                    label: 'Open office Work Request queue',
                                    detail: 'Return to the current office queue and continue accountable routing work.',
                                    href: '/transactions?view=office_queue',
                                    meta: 'Queue',
                                },
                            ]}
                        />
                    </aside>
                </div>
            </div>
        </AppLayout>
    );
}

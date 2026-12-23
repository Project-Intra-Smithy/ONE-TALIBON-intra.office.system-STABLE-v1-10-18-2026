import { Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, Building2, Paperclip } from 'lucide-react';
import EvidenceFields from '../../components/documents/EvidenceFields';
import OfficeCombobox from '../../components/portal/OfficeCombobox';
import Dialog from '../../components/ui/Dialog';
import { DateInput, ErrorSummary, FormField, PageHeader, RadioCardGroup } from '../../components/ui';
import AppLayout from '../../layouts/AppLayout';
import { humanizeSlug } from '../../lib/format';

type Department = {
    id: number;
    code: string;
    name: string;
    short_name?: string | null;
    branch: string;
    office_type?: string;
    active_user_count?: number;
    active_head_count?: number;
};

type Employee = {
    id: number;
    employee_number: string;
    full_name?: string | null;
    department_id: number;
    position_title: string;
};

type TransactionCreateForm = {
    transaction_type: string;
    routing_direction: 'incoming' | 'internal' | 'outgoing';
    source_document_no: string;
    document_received_at: string;
    received_date_note: string;
    external_sender_name: string;
    external_sender_organization: string;
    external_sender_contact: string;
    physical_attachments_note: string;
    routing_purposes: string[];
    routing_purpose_other: string;
    no_deadline: boolean;
    request_category: string;
    request_type: string;
    action_required: string;
    target_department_id: number | '';
    assigned_employee_id: number | '';
    priority: string;
    due_at: string;
    title: string;
    description: string;
    evidence: File[];
};

export type WorkRequestCreateProps = {
    departments: Department[];
    assignableEmployees: Employee[];
    actorDepartmentId?: number | null;
    actorEmployeeId?: number | null;
    intraOfficeDirectEnabled?: boolean;
    requestCategories: Record<string, string[]>;
    actionOptions: string[];
    priorityLabels?: Record<string, string>;
    directionOptions?: Record<string, string>;
    routingPurposeOptions?: Record<string, string>;
    informationalActions?: string[];
    onCancel?: () => void;
    compact?: boolean;
    formId?: string;
    hideFooter?: boolean;
};

const PRIORITY_OPTIONS = [
    { value: 'normal', label: 'Routine', description: '5-day standard SLA' },
    { value: 'high', label: 'Urgent', description: '3-day priority SLA' },
    { value: 'urgent', label: 'Immediate', description: '1-day immediate SLA' },
];

const DIRECTION_OPTIONS = [
    { value: 'internal', label: 'Internal', description: 'Between municipal offices' },
    { value: 'incoming', label: 'Incoming', description: 'External filing / submission' },
    { value: 'outgoing', label: 'Outgoing', description: 'Outbound letter / endorsement' },
];

const DEFAULT_PURPOSE_OPTIONS: Record<string, string> = {
    for_information_file: 'For information / file',
    for_review_evaluation: 'For review and evaluation',
    for_comments_recommendation: 'For comments / recommendation',
    for_appropriate_action: 'For appropriate action',
    for_compliance: 'For compliance',
    for_signature_approval: 'For signature / approval',
    for_coordination: 'For coordination',
    return_to_sender: 'Return to sender',
    other: 'Other',
};

/** Reusable GOV.UK/TCDS accessible Work Request form used both on /transactions/create and in the slide-over drawer. */
export function WorkRequestCreateForm({
    departments,
    assignableEmployees,
    actorDepartmentId = null,
    actorEmployeeId = null,
    intraOfficeDirectEnabled = true,
    requestCategories,
    actionOptions,
    routingPurposeOptions = DEFAULT_PURPOSE_OPTIONS,
    informationalActions = ['For Information', 'For Filing / Record'],
    onCancel,
    compact = false,
    formId,
    hideFooter = false,
}: WorkRequestCreateProps) {
    const categoryNames = Object.keys(requestCategories);
    const initialCategory = categoryNames[0] ?? '';
    const initialTargetDepartment =
        departments.find((department) => actorDepartmentId === null || department.id !== actorDepartmentId)?.id
        ?? departments[0]?.id
        ?? '';

    const { data, setData, post, processing, errors } = useForm<TransactionCreateForm>({
        transaction_type: 'internal_request',
        routing_direction: 'internal',
        source_document_no: '',
        document_received_at: '',
        received_date_note: '',
        external_sender_name: '',
        external_sender_organization: '',
        external_sender_contact: '',
        physical_attachments_note: '',
        routing_purposes: [],
        routing_purpose_other: '',
        no_deadline: false,
        request_category: initialCategory,
        request_type: requestCategories[initialCategory]?.[0] ?? '',
        action_required: actionOptions[0] ?? '',
        target_department_id: initialTargetDepartment,
        assigned_employee_id: '',
        priority: 'normal',
        due_at: '',
        title: '',
        description: '',
        evidence: [],
    });

    const requestTypes = requestCategories[data.request_category] ?? [];
    const isExternalDirection = data.routing_direction === 'incoming' || data.routing_direction === 'outgoing';
    const isNoDeadlineEligible =
        data.routing_direction === 'incoming'
        || informationalActions.includes(data.action_required);
    const hasOtherPurpose = data.routing_purposes.includes('other');
    const togglePurpose = (key: string) => {
        const exists = data.routing_purposes.includes(key);
        const next = exists
            ? data.routing_purposes.filter((item) => item !== key)
            : [...data.routing_purposes, key];
        setData('routing_purposes', next);
        if (key === 'other' && exists) {
            setData('routing_purpose_other', '');
        }
    };
    const isSameOfficeRequest =
        intraOfficeDirectEnabled
        && actorDepartmentId !== null
        && Number(data.target_department_id) === actorDepartmentId;
    const selectedDepartment = departments.find((d) => d.id === Number(data.target_department_id)) ?? null;
    const isUnstaffedOffice = selectedDepartment !== null && selectedDepartment.active_user_count === 0;
    const isSystemAdminOffice =
        selectedDepartment !== null
        && selectedDepartment.code === 'ADMIN'
        && (selectedDepartment.active_head_count ?? 0) === 0;
    const selectedEmployees = assignableEmployees.filter(
        (employee) =>
            employee.department_id === Number(data.target_department_id)
            && (!isSameOfficeRequest || actorEmployeeId === null || employee.id !== actorEmployeeId),
    );
    const evidenceHasError = Object.keys(errors).some((key) => key === 'evidence' || key.startsWith('evidence.'));

    return (
        <form
            id={formId}
            onSubmit={(event) => {
                event.preventDefault();
                if (processing) return;
                post('/transactions', { forceFormData: true });
            }}
            className="space-y-4"
            aria-label="Create Work Request"
            aria-busy={processing}
        >
            <ErrorSummary errors={errors as Record<string, string | undefined>} title="The work request could not be routed" />

            <RadioCardGroup
                legend="Classification (Routing Direction)"
                name="routing_direction"
                value={data.routing_direction}
                onChange={(next) => {
                    const dir = next as 'incoming' | 'internal' | 'outgoing';
                    setData((prev) => ({
                        ...prev,
                        routing_direction: dir,
                        ...(dir === 'internal'
                            ? {
                                  source_document_no: '',
                                  document_received_at: '',
                                  received_date_note: '',
                                  external_sender_name: '',
                                  external_sender_organization: '',
                                  external_sender_contact: '',
                                  physical_attachments_note: '',
                              }
                            : {}),
                        ...(dir !== 'incoming' && !informationalActions.includes(prev.action_required)
                            ? { no_deadline: false }
                            : {}),
                    }));
                }}
                options={DIRECTION_OPTIONS}
                error={errors.routing_direction}
            />

            {isExternalDirection && (
                <div className="space-y-3 rounded-lg border border-[var(--border-default)] bg-[var(--surface-recessed)] p-3.5">
                    <div className="text-xs font-bold uppercase tracking-wider text-[var(--brand-ink)]">
                        {data.routing_direction === 'incoming'
                            ? 'Incoming Document & External Sender Details'
                            : 'Outgoing Document & External Recipient Details'}
                    </div>
                    <div className={compact ? 'space-y-3' : 'grid gap-3 sm:grid-cols-2'}>
                        <FormField label="Original / Office Document No." htmlFor="wr-source-doc-no" optional error={errors.source_document_no}>
                            <input
                                id="wr-source-doc-no"
                                name="source_document_no"
                                type="text"
                                value={data.source_document_no}
                                onChange={(e) => setData('source_document_no', e.target.value)}
                                placeholder="e.g., MPZCO-2026-0729-02"
                                className="tcds-input"
                            />
                        </FormField>
                        <FormField label="Date Received" htmlFor="wr-doc-received-at" optional error={errors.document_received_at}>
                            <input
                                id="wr-doc-received-at"
                                name="document_received_at"
                                type="date"
                                value={data.document_received_at}
                                onChange={(e) => setData('document_received_at', e.target.value)}
                                className="tcds-input"
                            />
                        </FormField>
                        <FormField label="External Sender / Party Name" htmlFor="wr-ext-sender-name" optional error={errors.external_sender_name}>
                            <input
                                id="wr-ext-sender-name"
                                name="external_sender_name"
                                type="text"
                                value={data.external_sender_name}
                                onChange={(e) => setData('external_sender_name', e.target.value)}
                                placeholder="Contact person or representative"
                                className="tcds-input"
                            />
                        </FormField>
                        <FormField label="External Organization / Agency" htmlFor="wr-ext-sender-org" optional error={errors.external_sender_organization}>
                            <input
                                id="wr-ext-sender-org"
                                name="external_sender_organization"
                                type="text"
                                value={data.external_sender_organization}
                                onChange={(e) => setData('external_sender_organization', e.target.value)}
                                placeholder="Company, NGA, Barangay, or institution"
                                className="tcds-input"
                            />
                        </FormField>
                        <FormField label="Contact No. / Email" htmlFor="wr-ext-sender-contact" optional error={errors.external_sender_contact}>
                            <input
                                id="wr-ext-sender-contact"
                                name="external_sender_contact"
                                type="text"
                                value={data.external_sender_contact}
                                onChange={(e) => setData('external_sender_contact', e.target.value)}
                                placeholder="Phone number and/or email"
                                className="tcds-input"
                            />
                        </FormField>
                        <FormField label="Receipt Date Note" htmlFor="wr-received-note" optional error={errors.received_date_note}>
                            <input
                                id="wr-received-note"
                                name="received_date_note"
                                type="text"
                                value={data.received_date_note}
                                onChange={(e) => setData('received_date_note', e.target.value)}
                                placeholder="e.g., per request letter"
                                className="tcds-input"
                            />
                        </FormField>
                    </div>
                    <FormField label="Physical Attachments Note" htmlFor="wr-phys-attachments" optional error={errors.physical_attachments_note}>
                        <input
                            id="wr-phys-attachments"
                            name="physical_attachments_note"
                            type="text"
                            value={data.physical_attachments_note}
                            onChange={(e) => setData('physical_attachments_note', e.target.value)}
                            placeholder="e.g., Various (application package)"
                            className="tcds-input"
                        />
                    </FormField>
                </div>
            )}

            <div className={compact ? 'space-y-4' : 'grid gap-4 sm:grid-cols-2'}>
                <FormField label="Request Category" htmlFor="wr-category" required error={errors.request_category}>
                    <select
                        id="wr-category"
                        name="request_category"
                        value={data.request_category}
                        onChange={(event) => {
                            const category = event.target.value;
                            setData('request_category', category);
                            setData('request_type', requestCategories[category]?.[0] ?? '');
                        }}
                        className="tcds-input"
                        required
                    >
                        {categoryNames.map((category) => (
                            <option key={category} value={category}>
                                {humanizeSlug(category)}
                            </option>
                        ))}
                    </select>
                </FormField>

                <FormField label="Request Type" htmlFor="wr-type" required error={errors.request_type}>
                    <select
                        id="wr-type"
                        name="request_type"
                        value={data.request_type}
                        onChange={(event) => setData('request_type', event.target.value)}
                        className="tcds-input"
                        required
                    >
                        {requestTypes.map((requestType) => (
                            <option key={requestType} value={requestType}>
                                {requestType}
                            </option>
                        ))}
                    </select>
                </FormField>
            </div>

            <FormField label="Action Required (Authoritative Workflow Action)" htmlFor="wr-action" required error={errors.action_required}>
                <select
                    id="wr-action"
                    name="action_required"
                    value={data.action_required}
                    onChange={(event) => {
                        const nextAction = event.target.value;
                        setData('action_required', nextAction);
                        if (data.routing_direction !== 'incoming' && !informationalActions.includes(nextAction)) {
                            setData('no_deadline', false);
                        }
                    }}
                    className="tcds-input"
                    required
                >
                    {actionOptions.map((action) => (
                        <option key={action} value={action}>
                            {action}
                        </option>
                    ))}
                </select>
            </FormField>

            <details
                open={data.routing_purposes.length > 0 || Boolean(errors.routing_purposes || errors.routing_purpose_other) ? true : undefined}
                className="group rounded-lg border border-[var(--border-default)] bg-[var(--surface-recessed)]"
            >
                <summary className="flex min-h-11 cursor-pointer list-none items-center justify-between gap-3 px-3.5 py-2 text-sm font-semibold text-[var(--ink-primary)] marker:hidden">
                    <span>
                        Purpose of Routing Checkboxes (DRRAS)
                        <span className="ml-1.5 text-xs font-normal text-[var(--ink-secondary)]">
                            {data.routing_purposes.length > 0 ? `(${data.routing_purposes.length} selected)` : '(optional)'}
                        </span>
                    </span>
                    <span className="text-xs font-semibold text-[var(--brand-ink)] group-open:hidden">Select purposes</span>
                    <span className="hidden text-xs font-semibold text-[var(--brand-ink)] group-open:inline">Hide</span>
                </summary>
                <div className="space-y-2.5 border-t border-[var(--border-default)] p-3.5">
                    <p className="text-xs text-[var(--ink-secondary)]">
                        Check all applicable descriptive DRRAS purposes. Workflow authorization and executive approval remain governed by Action Required above.
                    </p>
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                        {Object.entries(routingPurposeOptions).map(([key, label]) => (
                            <label key={key} className="flex cursor-pointer items-center gap-2 text-xs font-medium text-[var(--ink-primary)]">
                                <input
                                    type="checkbox"
                                    checked={data.routing_purposes.includes(key)}
                                    onChange={() => togglePurpose(key)}
                                    className="h-4 w-4 rounded border-[var(--border-control)]"
                                />
                                <span>{label}</span>
                            </label>
                        ))}
                    </div>
                    {hasOtherPurpose && (
                        <FormField label="Specify Other Purpose" htmlFor="wr-purpose-other" required error={errors.routing_purpose_other}>
                            <input
                                id="wr-purpose-other"
                                name="routing_purpose_other"
                                type="text"
                                value={data.routing_purpose_other}
                                onChange={(e) => setData('routing_purpose_other', e.target.value)}
                                placeholder="Describe the other routing purpose"
                                className="tcds-input"
                                required
                            />
                        </FormField>
                    )}
                </div>
            </details>

            <div className="space-y-4">
                <OfficeCombobox
                    offices={departments}
                    value={data.target_department_id}
                    disabled={processing}
                    error={errors.target_department_id}
                    onChange={(id) => {
                        setData('target_department_id', id);
                        setData('assigned_employee_id', '');
                    }}
                />

                {isSameOfficeRequest && (
                    <div
                        role="status"
                        data-request-mode="intra_office_direct"
                        className="rounded-lg border border-[var(--border-default)] bg-[var(--brand-soft)] px-3.5 py-2.5 text-xs leading-5 text-[var(--ink-primary)]"
                    >
                        <strong>Same-department colleague request:</strong> Select an eligible colleague in your department. Your department head retains full oversight, reassignment, and independent completion validation authority.
                    </div>
                )}

                {isUnstaffedOffice && selectedDepartment && (
                    <div
                        role="status"
                        className="rounded-lg border border-[var(--status-warn-border)] bg-[var(--status-warn-bg)] px-3.5 py-2.5 text-xs leading-5 text-[var(--status-warn-fg)]"
                    >
                        <strong>Heads up — no active accounts in {selectedDepartment.short_name || selectedDepartment.name} yet:</strong> Nobody in this office can open or close requests until their portal accounts are activated. Consider choosing another active office if urgent.
                    </div>
                )}

                {isSystemAdminOffice && (
                    <div
                        role="status"
                        className="rounded-lg border border-[var(--status-warn-border)] bg-[var(--status-warn-bg)] px-3.5 py-2.5 text-xs leading-5 text-[var(--status-warn-fg)]"
                    >
                        <strong>System Administration (Technical IT) selected:</strong> System Administration cannot process or close routine municipal Work Requests. If you meant the <strong>Municipal Administrator&apos;s Office</strong>, select <strong>MUNICIPAL_ADMIN</strong> instead.
                    </div>
                )}

                <FormField
                    label="Assigned Person"
                    htmlFor="wr-assignee"
                    required={isSameOfficeRequest}
                    optional={!isSameOfficeRequest}
                    error={errors.assigned_employee_id}
                >
                    <select
                        id="wr-assignee"
                        name="assigned_employee_id"
                        value={data.assigned_employee_id}
                        onChange={(event) => setData('assigned_employee_id', event.target.value ? Number(event.target.value) : '')}
                        className="tcds-input"
                        required={isSameOfficeRequest}
                    >
                        <option value="">
                            {isSameOfficeRequest ? 'Select eligible colleague…' : 'Unassigned / office queue'}
                        </option>
                        {selectedEmployees.map((employee) => (
                            <option key={employee.id} value={employee.id}>
                                {employee.full_name || employee.employee_number} · {employee.position_title}
                            </option>
                        ))}
                    </select>
                </FormField>
            </div>

            {/* 3 mutually exclusive Priority choices -> visible Radio Cards per GOV.UK/modern-web-guidance */}
            <RadioCardGroup
                legend="Priority"
                name="priority"
                value={data.priority}
                onChange={(next) => setData('priority', next)}
                options={PRIORITY_OPTIONS}
                error={errors.priority}
            />

            <div className="space-y-2">
                {isNoDeadlineEligible && (
                    <label className="flex cursor-pointer items-start gap-2.5 rounded-lg border border-[var(--border-default)] bg-[var(--surface-recessed)] px-3.5 py-2.5 text-xs text-[var(--ink-primary)]">
                        <input
                            type="checkbox"
                            name="no_deadline"
                            checked={data.no_deadline}
                            onChange={(e) => {
                                const checked = e.target.checked;
                                setData('no_deadline', checked);
                                if (checked) {
                                    setData('due_at', '');
                                }
                            }}
                            className="mt-0.5 h-4 w-4 rounded border-[var(--border-control)]"
                        />
                        <span>
                            <strong>No deadline specified (Not indicated)</strong>
                            <span className="mt-0.5 block text-[11px] text-[var(--ink-secondary)]">
                                Explicitly records this {data.routing_direction === 'incoming' ? 'incoming' : 'informational'} transaction without a fixed deadline or Calendar due-date alert.
                            </span>
                        </span>
                    </label>
                )}
                {errors.no_deadline && (
                    <p role="alert" className="text-xs font-semibold text-[var(--status-danger-fg)]">
                        {errors.no_deadline}
                    </p>
                )}

                {!data.no_deadline && (
                    <FormField
                        label="Target Completion Date"
                        htmlFor="wr-due"
                        optional
                        hint="Leave blank to use the standard deadline for the selected priority (5/3/1 days)."
                        error={errors.due_at}
                    >
                        <DateInput
                            id="wr-due"
                            name="due_at"
                            value={data.due_at}
                            onChange={(next) => setData('due_at', next)}
                            presets="deadline"
                        />
                    </FormField>
                )}
            </div>

            <FormField
                label="Subject"
                htmlFor="wr-title"
                required
                hint="Write a concise summary of what requires office action."
                error={errors.title}
            >
                <input
                    id="wr-title"
                    name="title"
                    type="text"
                    value={data.title}
                    onChange={(event) => setData('title', event.target.value)}
                    placeholder="e.g., Annual Investment Program amendment endorsement"
                    className="tcds-input"
                    required
                />
            </FormField>

            <FormField label="Instructions / Details" htmlFor="wr-description" optional>
                <textarea
                    id="wr-description"
                    name="description"
                    value={data.description}
                    onChange={(event) => setData('description', event.target.value)}
                    rows={3}
                    placeholder="Provide scope, references, or specific instructions for the receiving office"
                    className="tcds-input min-h-24 resize-y"
                />
            </FormField>

            <details
                open={evidenceHasError || data.evidence.length > 0 ? true : undefined}
                className="group rounded-lg border border-[var(--border-default)] bg-[var(--surface-recessed)]"
            >
                <summary className="flex min-h-11 cursor-pointer list-none items-center justify-between gap-3 px-3.5 py-2 text-sm font-semibold text-[var(--ink-primary)] marker:hidden">
                    <span className="inline-flex items-center gap-2">
                        <Paperclip size={15} aria-hidden="true" />
                        <span>Supporting attachment</span>
                        <span className="text-xs font-normal text-[var(--ink-secondary)]">(optional)</span>
                    </span>
                    <span className="text-xs font-semibold text-[var(--brand-ink)] group-open:hidden">Add file</span>
                    <span className="hidden text-xs font-semibold text-[var(--brand-ink)] group-open:inline">Hide</span>
                </summary>
                <div className="border-t border-[var(--border-default)] p-3.5">
                    <EvidenceFields
                        files={data.evidence}
                        onChange={(files) => setData('evidence', files)}
                        errors={errors as Record<string, string | undefined>}
                        disabled={processing}
                        label="Work Request attachment"
                    />
                </div>
            </details>

            {!hideFooter && (
                <div className="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--border-default)] pt-4">
                    {onCancel ? (
                        <button type="button" onClick={onCancel} className="municipal-secondary-button">
                            Cancel
                        </button>
                    ) : (
                        <Link href="/transactions" className="municipal-secondary-button">
                            Cancel
                        </Link>
                    )}
                    <button
                        type="submit"
                        disabled={processing || departments.length === 0 || requestTypes.length === 0 || actionOptions.length === 0}
                        aria-busy={processing}
                        className="municipal-primary-button"
                    >
                        <Building2 size={16} aria-hidden="true" />
                        <span>{processing ? 'Submitting…' : 'Submit Work Request'}</span>
                        <ArrowRight size={16} aria-hidden="true" />
                    </button>
                </div>
            )}
        </form>
    );
}

export default function Create(props: WorkRequestCreateProps) {
    return (
        <AppLayout title="Create Work Request">
            <div className="civic-page mx-auto max-w-3xl">
                <PageHeader
                    eyebrow="Work Requests · New request"
                    title="Create Work Request"
                    subtitle="Route accountable work to the correct municipal office and responsible staff member."
                    actions={
                        <Link href="/transactions" className="municipal-secondary-button">
                            <ArrowLeft size={16} aria-hidden="true" />
                            <span>Back to Work Requests</span>
                        </Link>
                    }
                />
                <Dialog
                    open
                    onClose={() => router.visit('/transactions')}
                    title="New Work Request"
                    description="Route accountable work directly to an authorized municipal office."
                    variant="drawer-right"
                >
                    <WorkRequestCreateForm {...props} compact />
                </Dialog>
            </div>
        </AppLayout>
    );
}

import { useForm } from '@inertiajs/react';
import {
    Building2,
    CheckSquare,
    ClipboardCheck,
    FileCheck2,
    FileText,
    ListChecks,
    Paperclip,
    Plus,
    ShieldCheck,
    Square,
} from 'lucide-react';
import { useState } from 'react';
import { talibonAssets } from '../../branding/talibonAssets';
import { formatDatePH, formatDateTimePH, humanizeSlug } from '../../lib/format';
import { resolveOfficeLogo } from '../../lib/office-logo-map';
import { StatusBadge, toneForWorkState } from '../ui';
import type { DrrasAttribution, DrrasPayload, DrrasReviewEntry } from './drrasTypes';

function OfficeSealBadge({ officeCode, officeName }: { officeCode?: string | null; officeName: string }) {
    const logo = resolveOfficeLogo(officeCode);
    if (logo) {
        return (
            <img
                src={logo.src}
                alt={`${officeName} seal`}
                className="h-12 w-12 shrink-0 rounded-full border border-[var(--border-default)] bg-white object-contain p-0.5"
            />
        );
    }

    const monogram = (officeCode || officeName)
        .replace(/[^A-Za-z0-9]/g, '')
        .slice(0, 4)
        .toUpperCase() || 'LGU';

    return (
        <div
            aria-label={`${officeName} institutional emblem`}
            className="flex h-12 w-12 shrink-0 items-center justify-center rounded-full border border-[var(--border-default)] bg-[var(--surface-recessed)] text-xs font-extrabold tracking-wide text-[var(--brand-ink)]"
        >
            {monogram}
        </div>
    );
}

export function DrrasIdentificationCard({
    drras,
    status,
    dueState,
    requestMode,
    timeInCurrentOffice,
    isAssignmentAcknowledged,
    assignmentAcknowledgedAt,
}: {
    drras: DrrasPayload;
    status: string;
    dueState: string;
    requestMode?: string;
    timeInCurrentOffice: string;
    isAssignmentAcknowledged?: boolean;
    assignmentAcknowledgedAt?: string | null;
}) {
    const { institutionalHeader: header, identification: id, routingPurposes: purposes } = drras;
    const selectedSet = new Set(purposes.selected);

    const attachmentSummary = [
        `${id.digitalAttachmentCount} digital ${id.digitalAttachmentCount === 1 ? 'file' : 'files'}`,
        id.physicalAttachmentsNote ? `Physical: ${id.physicalAttachmentsNote}` : null,
    ]
        .filter(Boolean)
        .join(' · ');

    const dueDisplay = id.dueAt
        ? `${formatDatePH(id.dueAt)}${id.deadlineMode === 'sla_default' ? ' (Standard SLA)' : id.deadlineMode === 'explicit' ? ' (Explicit)' : ''}`
        : id.dueStatusText;

    return (
        <section className="tcds-card overflow-hidden" aria-label="Document identification and routing purpose">
            {/* Institutional Header Strip */}
            <div className="border-b border-[var(--border-default)] bg-[var(--surface-recessed)] px-4 py-3.5 sm:px-5">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex items-center gap-3 min-w-0">
                        <img
                            src={talibonAssets.municipalSeal}
                            alt="Municipality of Talibon seal"
                            className="h-12 w-12 shrink-0 rounded-full border border-[var(--border-default)] bg-white object-contain p-0.5"
                        />
                        <div className="min-w-0">
                            <p className="text-[11px] font-semibold uppercase tracking-wider text-[var(--ink-secondary)]">
                                {header.republic} · {header.province} · {header.municipality}
                            </p>
                            <p className="truncate text-xs font-bold uppercase tracking-wide text-[var(--brand-ink)]">
                                {header.officeName}
                            </p>
                            <p className="text-xs font-extrabold uppercase tracking-wider text-[var(--ink-primary)]">
                                {header.documentTitle}
                            </p>
                        </div>
                    </div>
                    <div className="flex shrink-0 items-center gap-2.5 self-start sm:self-center">
                        <div className="flex flex-wrap items-center gap-1.5">
                            <StatusBadge tone={toneForWorkState(status)}>{humanizeSlug(status)}</StatusBadge>
                            <StatusBadge tone={toneForWorkState(id.priority.value)}>{id.priority.label}</StatusBadge>
                            <StatusBadge tone={toneForWorkState(dueState)}>{humanizeSlug(dueState)}</StatusBadge>
                        </div>
                        <OfficeSealBadge officeCode={header.officeCode} officeName={header.officeName} />
                    </div>
                </div>
            </div>

            {/* Subject & Instructions */}
            <div className="border-b border-[var(--border-default)] px-4 py-4 sm:px-5">
                <div className="flex flex-wrap items-center gap-2 text-xs">
                    <span className="font-mono font-bold uppercase tracking-wider text-[var(--brand-ink)]">
                        {id.documentNo}
                    </span>
                    {id.hasDistinctSourceDocumentNo && (
                        <span className="rounded-full border border-[var(--border-default)] bg-[var(--surface-recessed)] px-2 py-0.5 font-mono text-[11px] font-semibold text-[var(--ink-secondary)]">
                            System Ref: {id.systemReference}
                        </span>
                    )}
                    {id.classification.value && (
                        <StatusBadge tone={toneForWorkState(id.classification.value)}>
                            {id.classification.label}
                        </StatusBadge>
                    )}
                    {requestMode === 'intra_office_direct' && (
                        <span className="rounded-full border border-[var(--border-default)] bg-[var(--brand-soft)] px-2 py-0.5 text-[11px] font-semibold text-[var(--brand-ink)]">
                            Same-Office Request
                        </span>
                    )}
                </div>
                <h1 className="mt-1.5 text-xl font-extrabold leading-snug tracking-tight text-[var(--ink-primary)] sm:text-2xl">
                    {id.subject}
                </h1>
                {id.description && (
                    <p className="mt-1.5 max-w-4xl whitespace-pre-wrap text-sm leading-6 text-[var(--ink-secondary)]">
                        {id.description}
                    </p>
                )}
            </div>

            {/* 2-Column Paired Document Identification Grid */}
            <dl
                data-drras-identification="true"
                className="grid grid-cols-1 divide-y divide-[var(--border-default)] text-sm sm:grid-cols-2 sm:divide-y-0"
            >
                <IdentificationCell
                    label="Document No."
                    value={id.documentNo}
                    subValue={id.hasDistinctSourceDocumentNo ? `System Transaction Ref: ${id.systemReference}` : 'System Transaction Reference'}
                    mono
                />
                <IdentificationCell
                    label="Date Received"
                    value={
                        id.dateReceived
                            ? id.dateReceivedHasTime === false
                                ? formatDatePH(id.dateReceived)
                                : formatDateTimePH(id.dateReceived)
                            : 'Not recorded'
                    }
                    subValue={id.dateReceivedNote ?? `Time in current office: ${timeInCurrentOffice}`}
                />
                <IdentificationCell
                    label="Sender / Office"
                    value={id.senderLabel}
                    subValue={id.senderIsExternal ? 'External sender / party' : 'Originating municipal office'}
                />
                <IdentificationCell
                    label="Contact No. / Email"
                    value={id.contactInfo || (id.senderIsExternal ? 'Not provided' : 'Internal municipal office')}
                />
                <IdentificationCell
                    label="Addressee / Assigned To"
                    value={id.assignedTo?.name ? `${id.addresseeShortName || id.addresseeOffice} · ${id.assignedTo.name}` : id.addresseeOffice}
                    subValue={
                        id.assignedTo
                            ? `${id.assignedTo.position || 'Assigned officer'} · ${
                                  isAssignmentAcknowledged
                                      ? `Acknowledged${assignmentAcknowledgedAt ? ` (${formatDateTimePH(assignmentAcknowledgedAt)})` : ''}`
                                      : 'Awaiting acknowledgment'
                              }`
                            : 'Office queue (unassigned)'
                    }
                />
                <IdentificationCell
                    label="No. of Attachments"
                    value={attachmentSummary}
                />
                <IdentificationCell
                    label="Due Date"
                    value={dueDisplay}
                    danger={dueState === 'overdue'}
                />
                <IdentificationCell
                    label="Priority & Classification"
                    value={`${id.priority.label} · ${id.classification.label}`}
                    subValue="Classification indicates routing direction, separate from document confidentiality."
                />
            </dl>

            {/* Action Required / Purpose of Routing */}
            <div
                data-drras-purposes="true"
                className="border-t border-[var(--border-default)] bg-[var(--surface-recessed)] px-4 py-3.5 sm:px-5"
            >
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="text-xs font-bold uppercase tracking-wider text-[var(--ink-primary)]">
                        Action Required / Purpose of Routing
                    </div>
                    {purposes.executableAction && (
                        <div className="inline-flex items-center gap-1.5 rounded-full border border-[var(--brand-primary)]/30 bg-[var(--brand-soft)] px-2.5 py-0.5 text-xs font-bold text-[var(--brand-ink)]">
                            <span>Authoritative Workflow Action:</span>
                            <span>{purposes.executableAction}</span>
                        </div>
                    )}
                </div>

                <div className="mt-2.5 grid grid-cols-1 gap-1.5 sm:grid-cols-2 lg:grid-cols-3">
                    {purposes.options.map((opt) => {
                        const checked = selectedSet.has(opt.key);
                        const labelText = opt.key === 'other' && purposes.otherText
                            ? `${opt.label}: ${purposes.otherText}`
                            : opt.label;
                        return (
                            <div
                                key={opt.key}
                                className={`flex items-center gap-2 rounded-md px-2 py-1 text-xs ${
                                    checked
                                        ? 'bg-[var(--surface-card)] font-semibold text-[var(--ink-primary)] ring-1 ring-[var(--brand-primary)]/40'
                                        : 'text-[var(--ink-secondary)]'
                                }`}
                            >
                                {checked ? (
                                    <CheckSquare size={14} aria-hidden="true" className="shrink-0 text-[var(--brand-primary)]" />
                                ) : (
                                    <Square size={14} aria-hidden="true" className="shrink-0 opacity-50" />
                                )}
                                <span className="truncate">{labelText}</span>
                            </div>
                        );
                    })}
                </div>
                {purposes.selected.length === 0 && (
                    <p className="mt-2 text-[11px] text-[var(--ink-secondary)]">
                        No descriptive DRRAS routing-purpose checkboxes were recorded on this transaction; routing follows the authoritative workflow action above.
                    </p>
                )}
            </div>
        </section>
    );
}

function IdentificationCell({
    label,
    value,
    subValue,
    mono = false,
    danger = false,
}: {
    label: string;
    value: string;
    subValue?: string | null;
    mono?: boolean;
    danger?: boolean;
}) {
    return (
        <div className="border-b border-[var(--border-default)] px-4 py-2.5 sm:odd:border-r sm:px-5">
            <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--ink-secondary)]">{label}</dt>
            <dd
                className={`mt-0.5 break-words font-semibold ${mono ? 'font-mono text-xs sm:text-sm' : 'text-sm'} ${
                    danger ? 'text-[var(--status-danger-fg)]' : 'text-[var(--ink-primary)]'
                }`}
            >
                {value}
            </dd>
            {subValue && <dd className="mt-0.5 text-xs text-[var(--ink-secondary)]">{subValue}</dd>}
        </div>
    );
}

export function DrrasRoutingTable({ drras }: { drras: DrrasPayload }) {
    const rows = drras.routingRows;

    return (
        <section
            className="tcds-card overflow-hidden"
            aria-labelledby="drras-routing-heading"
            data-drras-routing-table="true"
        >
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--border-default)] bg-[var(--surface-recessed)] px-4 py-3 sm:px-5">
                <div>
                    <h2 id="drras-routing-heading" className="text-sm font-bold text-[var(--ink-primary)]">
                        Routing and Action Information
                    </h2>
                    <p className="text-xs text-[var(--ink-secondary)]">
                        Authoritative executed routing ledger · actual receipt and release timestamps only
                    </p>
                </div>
                <span className="text-xs font-semibold text-[var(--ink-secondary)]">
                    {rows.length} {rows.length === 1 ? 'routing hop' : 'routing hops'}
                </span>
            </div>

            {rows.length === 0 ? (
                <div className="px-4 py-6 text-center text-xs text-[var(--ink-secondary)]">
                    No executed routing events recorded yet.
                </div>
            ) : (
                <div tabIndex={0} role="region" aria-labelledby="drras-routing-heading" className="overflow-x-auto">
                    <table className="tcds-table" data-stack-mobile="true">
                        <thead>
                            <tr>
                                <th scope="col">From</th>
                                <th scope="col">Date / Time Received</th>
                                <th scope="col">To</th>
                                <th scope="col">Date / Time Released</th>
                                <th scope="col">Action Required / Taken · Remarks / Status</th>
                                <th scope="col">Accountable Actor</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr key={row.id}>
                                    <td data-label="From" className="max-w-[160px] break-words text-xs font-semibold text-[var(--ink-primary)]">
                                        {row.from}
                                    </td>
                                    <td data-label="Received" className="text-xs text-[var(--ink-secondary)]">
                                        {row.receivedAt
                                            ? row.receivedAtHasTime === false
                                                ? formatDatePH(row.receivedAt)
                                                : formatDateTimePH(row.receivedAt)
                                            : '—'}
                                    </td>
                                    <td data-label="To" className="text-xs font-semibold text-[var(--brand-ink)]">
                                        {row.to}
                                    </td>
                                    <td data-label="Released" className="text-xs text-[var(--ink-secondary)]">
                                        {row.releasedAt ? formatDateTimePH(row.releasedAt) : 'In current office'}
                                    </td>
                                    <td data-label="Action & Remarks" className="min-w-[180px]">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <span className="text-xs font-bold text-[var(--ink-primary)]">
                                                {humanizeSlug(row.action)}
                                            </span>
                                            {row.status && (
                                                <StatusBadge tone={toneForWorkState(row.status)}>
                                                    {humanizeSlug(row.status)}
                                                </StatusBadge>
                                            )}
                                            {row.evidenceCount > 0 && (
                                                <span className="inline-flex items-center gap-1 rounded bg-[var(--surface-recessed)] px-1.5 py-0.5 text-[11px] font-medium text-[var(--ink-secondary)]">
                                                    <Paperclip size={11} aria-hidden="true" />
                                                    {row.evidenceCount}
                                                </span>
                                            )}
                                        </div>
                                        {row.remarks && (
                                            <p className="mt-1 whitespace-pre-wrap text-xs leading-5 text-[var(--ink-secondary)]">
                                                {row.remarks}
                                            </p>
                                        )}
                                        {row.inOfficeActions.length > 0 && (
                                            <ul className="mt-2 space-y-1.5 border-l-2 border-[var(--border-default)] pl-2.5 text-xs">
                                                {row.inOfficeActions.map((act) => (
                                                    <li key={act.id} className="text-[var(--ink-secondary)]">
                                                        <span className="font-semibold text-[var(--ink-primary)]">
                                                            {humanizeSlug(act.action)}
                                                        </span>
                                                        {' · '}
                                                        <span>{act.actorName}</span>
                                                        {act.occurredAt && (
                                                            <span> · {formatDateTimePH(act.occurredAt)}</span>
                                                        )}
                                                        {act.remarks && (
                                                            <div className="mt-0.5 whitespace-pre-wrap text-[11px] text-[var(--ink-secondary)]">
                                                                {act.remarks}
                                                            </div>
                                                        )}
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                    </td>
                                    <td data-label="Actor" className="whitespace-nowrap">
                                        <div className="flex items-center gap-2">
                                            <span
                                                title={row.actorName}
                                                className="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-[var(--brand-soft)] font-mono text-[11px] font-bold text-[var(--brand-ink)]"
                                            >
                                                {row.actorInitials}
                                            </span>
                                            <div className="min-w-0">
                                                <div className="truncate text-xs font-semibold text-[var(--ink-primary)]">
                                                    {row.actorName}
                                                </div>
                                                {row.actorPosition && (
                                                    <div className="truncate text-[11px] text-[var(--ink-secondary)]">
                                                        {row.actorPosition}
                                                    </div>
                                                )}
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}

export function DrrasTechnicalReviewPanel({
    transactionId,
    drras,
    canRecordReviewEntry,
    returnTo,
}: {
    transactionId: number;
    drras: DrrasPayload;
    canRecordReviewEntry: boolean;
    returnTo: string;
}) {
    const { findings, recommendations, hasEntries, linkableDocuments } = drras.technicalReview;
    const [showComposer, setShowComposer] = useState(false);

    const form = useForm({
        entry_type: 'finding' as 'finding' | 'recommendation',
        content: '',
        proposed_next_target: '',
        document_public_id: '',
        return_to: returnTo,
    });

    const submitEntry = (event: React.FormEvent) => {
        event.preventDefault();
        if (form.processing) return;
        form.post(`/transactions/${transactionId}/review-entries`, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('content', 'proposed_next_target', 'document_public_id');
                setShowComposer(false);
            },
        });
    };

    return (
        <section
            className="tcds-card overflow-hidden"
            aria-labelledby="drras-technical-review-heading"
            data-drras-technical-review="true"
        >
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--border-default)] bg-[var(--surface-recessed)] px-4 py-3 sm:px-5">
                <div className="flex items-center gap-2">
                    <ListChecks size={16} aria-hidden="true" className="text-[var(--brand-ink)]" />
                    <div>
                        <h2 id="drras-technical-review-heading" className="text-sm font-bold text-[var(--ink-primary)]">
                            Technical Review
                        </h2>
                        <p className="text-xs text-[var(--ink-secondary)]">
                            Append-only substantive findings and recommended next actions (optional for routine requests)
                        </p>
                    </div>
                </div>
                {canRecordReviewEntry && (
                    <button
                        type="button"
                        onClick={() => setShowComposer((open) => !open)}
                        className="municipal-secondary-button"
                    >
                        <Plus size={14} aria-hidden="true" />
                        <span>{showComposer ? 'Close form' : 'Add Finding / Recommendation'}</span>
                    </button>
                )}
            </div>

            {canRecordReviewEntry && showComposer && (
                <form
                    onSubmit={submitEntry}
                    className="space-y-3 border-b border-[var(--border-default)] bg-[var(--brand-soft)]/40 px-4 py-4 sm:px-5"
                    aria-label="Record technical review entry"
                >
                    <div className="grid gap-3 sm:grid-cols-2">
                        <label className="block text-xs font-bold text-[var(--ink-primary)]">
                            <span>Entry Type</span>
                            <select
                                value={form.data.entry_type}
                                onChange={(e) => form.setData('entry_type', e.target.value as 'finding' | 'recommendation')}
                                className="tcds-input mt-1"
                            >
                                <option value="finding">Finding / Observation</option>
                                <option value="recommendation">Recommendation / Required Next Action</option>
                            </select>
                        </label>
                        {linkableDocuments.length > 0 && (
                            <label className="block text-xs font-bold text-[var(--ink-primary)]">
                                <span>Reference Supporting Document (optional)</span>
                                <select
                                    value={form.data.document_public_id}
                                    onChange={(e) => form.setData('document_public_id', e.target.value)}
                                    className="tcds-input mt-1"
                                >
                                    <option value="">None</option>
                                    {linkableDocuments.map((doc) => (
                                        <option key={doc.publicId} value={doc.publicId}>
                                            {doc.name}
                                        </option>
                                    ))}
                                </select>
                            </label>
                        )}
                    </div>

                    <label className="block text-xs font-bold text-[var(--ink-primary)]">
                        <span>
                            {form.data.entry_type === 'finding'
                                ? 'Substantive Finding / Observation'
                                : 'Recommendation / Required Next Action'}
                        </span>
                        <textarea
                            rows={3}
                            value={form.data.content}
                            onChange={(e) => form.setData('content', e.target.value)}
                            placeholder={
                                form.data.entry_type === 'finding'
                                    ? 'Record verified facts, technical measurements, clearances checked, or discrepancies observed…'
                                    : 'Record required corrective documents, clearances, or recommended next institutional action…'
                            }
                            className="tcds-input mt-1 min-h-20 resize-y"
                            required
                        />
                        {form.errors.content && (
                            <span role="alert" className="mt-1 block text-xs font-semibold text-[var(--status-danger-fg)]">
                                {form.errors.content}
                            </span>
                        )}
                    </label>

                    {form.data.entry_type === 'recommendation' && (
                        <label className="block text-xs font-bold text-[var(--ink-primary)]">
                            <span>Proposed Next Office / Party (optional — advisory only, does not route)</span>
                            <input
                                type="text"
                                value={form.data.proposed_next_target}
                                onChange={(e) => form.setData('proposed_next_target', e.target.value)}
                                placeholder="e.g., Applicant / Sangguniang Bayan / Municipal Assessor"
                                className="tcds-input mt-1"
                            />
                        </label>
                    )}

                    <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                        <span className="text-[11px] text-[var(--ink-secondary)]">
                            Entries are append-only and permanently attributed to your account; add a supplementary entry to clarify or update earlier findings.
                        </span>
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                onClick={() => setShowComposer(false)}
                                className="municipal-secondary-button"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                disabled={form.processing || form.data.content.trim().length < 3}
                                className="municipal-primary-button disabled:opacity-50"
                            >
                                {form.processing ? 'Saving…' : 'Record Entry'}
                            </button>
                        </div>
                    </div>
                </form>
            )}

            {!hasEntries ? (
                <div className="px-4 py-4 text-xs text-[var(--ink-secondary)] sm:px-5">
                    No technical findings or recommendations recorded. Routine requests do not require a technical review unless substantive evaluation is needed.
                </div>
            ) : (
                <div className="divide-y divide-[var(--border-default)]">
                    <ReviewSubsection
                        title="Findings / Observations"
                        emptyLabel="No findings recorded yet."
                        entries={findings}
                    />
                    <ReviewSubsection
                        title="Recommendations / Required Next Action"
                        emptyLabel="No recommendations recorded yet."
                        entries={recommendations}
                    />
                </div>
            )}
        </section>
    );
}

function ReviewSubsection({
    title,
    emptyLabel,
    entries,
}: {
    title: string;
    emptyLabel: string;
    entries: DrrasReviewEntry[];
}) {
    return (
        <div className="px-4 py-3.5 sm:px-5">
            <h3 className="text-xs font-bold uppercase tracking-wider text-[var(--brand-ink)]">{title}</h3>
            {entries.length === 0 ? (
                <p className="mt-1.5 text-xs text-[var(--ink-secondary)]">{emptyLabel}</p>
            ) : (
                <ol className="mt-2 space-y-2.5">
                    {entries.map((entry) => (
                        <li
                            key={entry.id}
                            className="rounded-lg border border-[var(--border-default)] bg-[var(--surface-recessed)]/60 p-3 text-sm"
                        >
                            <div className="flex items-start gap-2.5">
                                <span className="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[var(--brand-soft)] font-mono text-xs font-bold text-[var(--brand-ink)]">
                                    {entry.entryNumber}
                                </span>
                                <div className="min-w-0 flex-1">
                                    <p className="whitespace-pre-wrap text-sm leading-6 text-[var(--ink-primary)]">
                                        {entry.content}
                                    </p>
                                    {entry.proposedNextTarget && (
                                        <div className="mt-1.5 inline-flex items-center gap-1.5 rounded-md border border-[var(--border-default)] bg-[var(--surface-card)] px-2 py-0.5 text-[11px] font-semibold text-[var(--brand-ink)]">
                                            <Building2 size={12} aria-hidden="true" />
                                            <span>Proposed next target (not yet routed): {entry.proposedNextTarget}</span>
                                        </div>
                                    )}
                                    {entry.document && (
                                        <div className="mt-1.5 inline-flex items-center gap-1.5 rounded-md border border-[var(--border-default)] bg-[var(--surface-card)] px-2 py-0.5 text-[11px] font-medium text-[var(--ink-secondary)]">
                                            <FileText size={12} aria-hidden="true" />
                                            <span>Ref: {entry.document.name}</span>
                                        </div>
                                    )}
                                    <div className="mt-1.5 text-[11px] text-[var(--ink-secondary)]">
                                        <span className="font-semibold text-[var(--ink-primary)]">{entry.actorName}</span>
                                        {entry.actorPosition && <span> · {entry.actorPosition}</span>}
                                        {entry.departmentName && <span> · {entry.departmentName}</span>}
                                        {entry.createdAt && <span> · {formatDateTimePH(entry.createdAt)}</span>}
                                    </div>
                                </div>
                            </div>
                        </li>
                    ))}
                </ol>
            )}
        </div>
    );
}

export function DrrasDispositionCard({ drras }: { drras: DrrasPayload }) {
    const { disposition } = drras;
    const { actionApproval } = disposition;

    return (
        <section
            className="tcds-card overflow-hidden"
            aria-labelledby="drras-disposition-heading"
            data-drras-disposition="true"
        >
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--border-default)] bg-[var(--surface-recessed)] px-4 py-3 sm:px-5">
                <div className="flex items-center gap-2">
                    <ClipboardCheck size={16} aria-hidden="true" className="text-[var(--brand-ink)]" />
                    <h2 id="drras-disposition-heading" className="text-sm font-bold text-[var(--ink-primary)]">
                        Institutional Attribution &amp; Final Disposition
                    </h2>
                </div>
                <StatusBadge
                    tone={
                        actionApproval.approvedChecked || actionApproval.notedChecked || actionApproval.dispositionLabel === 'Completed & Closed'
                            ? 'ok'
                            : actionApproval.disapprovedChecked || actionApproval.dispositionLabel === 'Cancelled / Withdrawn'
                                ? 'danger'
                                : 'neutral'
                    }
                >
                    {actionApproval.dispositionLabel}
                </StatusBadge>
            </div>

            <div className="grid divide-y divide-[var(--border-default)] md:grid-cols-3 md:divide-x md:divide-y-0">
                <div className="p-4">
                    <div className="text-[11px] font-bold uppercase tracking-wider text-[var(--ink-secondary)]">
                        Prepared / Reviewed By
                    </div>
                    <div className="mt-2 space-y-2.5">
                        <AttributionBlock label="Prepared" attr={disposition.prepared} emptyText="Not recorded" />
                        <AttributionBlock label="Reviewed" attr={disposition.reviewed} emptyText="Pending review" />
                    </div>
                </div>

                <div className="p-4">
                    <div className="text-[11px] font-bold uppercase tracking-wider text-[var(--ink-secondary)]">
                        Recommended By
                    </div>
                    <div className="mt-2">
                        <AttributionBlock
                            label="Endorsement"
                            attr={disposition.recommended}
                            emptyText="No explicit endorsement recorded"
                        />
                    </div>
                </div>

                <div className="p-4">
                    <div className="text-[11px] font-bold uppercase tracking-wider text-[var(--ink-secondary)]">
                        Action / Approval
                    </div>
                    <div className="mt-2 flex flex-wrap gap-3 text-xs font-semibold text-[var(--ink-primary)]">
                        <DispositionCheckbox label="Approved" checked={actionApproval.approvedChecked} />
                        <DispositionCheckbox label="Disapproved" checked={actionApproval.disapprovedChecked} />
                        <DispositionCheckbox label="Noted" checked={actionApproval.notedChecked} />
                    </div>
                    <div className="mt-2.5">
                        <AttributionBlock
                            label="Disposition"
                            attr={actionApproval.decidedBy}
                            emptyText="Pending final action"
                        />
                    </div>
                </div>
            </div>

            <div className="flex items-center gap-2 border-t border-[var(--border-default)] bg-[var(--surface-recessed)]/70 px-4 py-2 text-[11px] text-[var(--ink-secondary)] sm:px-5">
                <ShieldCheck size={13} aria-hidden="true" className="shrink-0 text-[var(--brand-ink)]" />
                <span>{disposition.electronicAttributionNotice}</span>
            </div>
        </section>
    );
}

function DispositionCheckbox({ label, checked }: { label: string; checked: boolean }) {
    return (
        <span className={`inline-flex items-center gap-1 ${checked ? 'text-[var(--brand-ink)] font-bold' : 'text-[var(--ink-secondary)]'}`}>
            {checked ? <FileCheck2 size={14} aria-hidden="true" /> : <Square size={14} aria-hidden="true" className="opacity-50" />}
            <span>{label}</span>
        </span>
    );
}

function AttributionBlock({
    label,
    attr,
    emptyText,
}: {
    label: string;
    attr?: DrrasAttribution | null;
    emptyText: string;
}) {
    if (!attr) {
        return (
            <div className="text-xs text-[var(--ink-secondary)]">
                <span className="font-semibold">{label}:</span> <span className="italic">{emptyText}</span>
            </div>
        );
    }

    return (
        <div className="text-xs">
            <div className="font-bold text-[var(--ink-primary)]">{attr.name}</div>
            {(attr.position || attr.office) && (
                <div className="text-[11px] text-[var(--ink-secondary)]">
                    {[attr.position, attr.office].filter(Boolean).join(' · ')}
                </div>
            )}
            <div className="text-[11px] text-[var(--ink-secondary)]">
                {attr.actionLabel}
                {attr.recordedAt ? ` · ${formatDateTimePH(attr.recordedAt)}` : ''}
            </div>
            {attr.remarks && (
                <div className="mt-1 rounded bg-[var(--surface-recessed)] px-2 py-1 text-[11px] italic text-[var(--ink-secondary)]">
                    “{attr.remarks}”
                </div>
            )}
        </div>
    );
}

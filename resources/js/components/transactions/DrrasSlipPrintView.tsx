import { talibonAssets } from '../../branding/talibonAssets';
import { formatDatePH, formatDateTimePH, humanizeSlug } from '../../lib/format';
import { resolveOfficeLogo } from '../../lib/office-logo-map';
import type { DrrasAttribution, DrrasPayload } from './drrasTypes';

function PrintBox({ checked, label }: { checked: boolean; label: string }) {
    return (
        <span className="drras-print-checkbox">
            <span className="drras-print-box" aria-hidden="true">
                {checked ? '☑' : '☐'}
            </span>
            <span>{label}</span>
        </span>
    );
}

function PrintSignOffCell({
    attr,
    emptyText,
}: {
    attr?: DrrasAttribution | null;
    emptyText: string;
}) {
    if (!attr) {
        return (
            <div className="drras-print-sign-body">
                <div className="drras-print-sign-space" />
                <div className="drras-print-muted">{emptyText}</div>
            </div>
        );
    }

    return (
        <div className="drras-print-sign-body">
            <div className="drras-print-sign-space" />
            <div className="drras-print-sign-name">{attr.name}</div>
            {(attr.position || attr.office) && (
                <div className="drras-print-sign-meta">
                    {[attr.position, attr.office].filter(Boolean).join(' · ')}
                </div>
            )}
            <div className="drras-print-sign-meta">
                {attr.actionLabel}
                {attr.recordedAt ? ` · ${formatDateTimePH(attr.recordedAt)}` : ''}
            </div>
        </div>
    );
}

/**
 * Faithful printable Document Routing, Review and Action Slip (DRRAS) rendered
 * exclusively in @media print (including browser Save-as-PDF) without altering
 * interactive UI or N03 custody close documents.
 */
export default function DrrasSlipPrintView({
    drras,
    isTerminal,
}: {
    drras: DrrasPayload;
    isTerminal: boolean;
}) {
    const {
        institutionalHeader: header,
        identification: id,
        routingPurposes: purposes,
        routingRows,
        technicalReview,
        disposition,
    } = drras;

    const officeLogo = resolveOfficeLogo(header.officeCode);
    const selectedPurposes = new Set(purposes.selected);

    const attachmentLabel = [
        `${id.digitalAttachmentCount} digital ${id.digitalAttachmentCount === 1 ? 'file' : 'files'}`,
        id.physicalAttachmentsNote || null,
    ]
        .filter(Boolean)
        .join(' · ');

    const blankReserveRows = isTerminal ? 0 : Math.max(0, (technicalReview.hasEntries ? 2 : 3) - routingRows.length);
    const printedAt = formatDateTimePH(new Date().toISOString());

    return (
        <article className="drras-print-surface" aria-label="Printable Document Routing, Review and Action Slip">
            {/* 1. Institutional Letterhead */}
            <header className="drras-print-header">
                <div className="drras-print-seal-slot">
                    <img src={talibonAssets.municipalSeal} alt="Municipality of Talibon seal" className="drras-print-seal" />
                </div>
                <div className="drras-print-header-text">
                    <div className="drras-print-republic">{header.republic}</div>
                    <div className="drras-print-geo">{header.province}</div>
                    <div className="drras-print-geo">{header.municipality}</div>
                    <div className="drras-print-office">{header.officeName.toUpperCase()}</div>
                    <h1 className="drras-print-title">{header.documentTitle}</h1>
                </div>
                <div className="drras-print-seal-slot">
                    {officeLogo ? (
                        <img src={officeLogo.src} alt={`${header.officeName} seal`} className="drras-print-seal" />
                    ) : (
                        <div className="drras-print-seal-fallback">
                            {(header.officeCode || 'LGU').slice(0, 6)}
                        </div>
                    )}
                </div>
            </header>

            {/* 2. Document Identification Grid (5 rows x 4 cells) */}
            <table className="drras-print-grid drras-print-id-table">
                <tbody>
                    <tr>
                        <th scope="row" className="drras-print-label">DOCUMENT NO.</th>
                        <td className="drras-print-value">
                            <strong>{id.documentNo}</strong>
                            {id.hasDistinctSourceDocumentNo && (
                                <div className="drras-print-sub">System Ref: {id.systemReference}</div>
                            )}
                        </td>
                        <th scope="row" className="drras-print-label">DATE RECEIVED</th>
                        <td className="drras-print-value">
                            {id.dateReceived
                                ? id.dateReceivedHasTime === false
                                    ? formatDatePH(id.dateReceived)
                                    : formatDateTimePH(id.dateReceived)
                                : 'Not recorded'}
                            {id.dateReceivedNote && <div className="drras-print-sub">({id.dateReceivedNote})</div>}
                        </td>
                    </tr>
                    <tr>
                        <th scope="row" className="drras-print-label">SENDER / OFFICE</th>
                        <td className="drras-print-value">{id.senderLabel}</td>
                        <th scope="row" className="drras-print-label">CONTACT NO. / EMAIL</th>
                        <td className="drras-print-value">{id.contactInfo || (id.senderIsExternal ? 'Not provided' : 'Internal office')}</td>
                    </tr>
                    <tr>
                        <th scope="row" className="drras-print-label">SUBJECT / TITLE</th>
                        <td className="drras-print-value">
                            <strong>{id.subject}</strong>
                            {id.description && <div className="drras-print-sub">{id.description}</div>}
                        </td>
                        <th scope="row" className="drras-print-label">NO. OF ATTACHMENTS</th>
                        <td className="drras-print-value">{attachmentLabel}</td>
                    </tr>
                    <tr>
                        <th scope="row" className="drras-print-label">ADDRESSEE / ASSIGNED TO</th>
                        <td className="drras-print-value">
                            {id.addresseeOffice}
                            {id.assignedTo?.name && (
                                <div className="drras-print-sub">
                                    {id.assignedTo.name}
                                    {id.assignedTo.position ? ` — ${id.assignedTo.position}` : ''}
                                </div>
                            )}
                        </td>
                        <th scope="row" className="drras-print-label">DUE DATE</th>
                        <td className="drras-print-value">
                            {id.dueAt ? formatDatePH(id.dueAt) : id.dueStatusText}
                        </td>
                    </tr>
                    <tr>
                        <th scope="row" className="drras-print-label">PRIORITY</th>
                        <td className="drras-print-value">
                            <div className="drras-print-inline-checks">
                                <PrintBox checked={id.priority.value === 'normal'} label="Routine" />
                                <PrintBox checked={id.priority.value === 'high'} label="Urgent" />
                                <PrintBox checked={id.priority.value === 'urgent'} label="Immediate" />
                            </div>
                        </td>
                        <th scope="row" className="drras-print-label">CLASSIFICATION</th>
                        <td className="drras-print-value">
                            <div className="drras-print-inline-checks">
                                <PrintBox checked={id.classification.value === 'incoming'} label="Incoming" />
                                <PrintBox checked={id.classification.value === 'internal'} label="Internal" />
                                <PrintBox checked={id.classification.value === 'outgoing'} label="Outgoing" />
                            </div>
                            {!id.classification.value && (
                                <div className="drras-print-sub">Historical classification not recorded</div>
                            )}
                        </td>
                    </tr>
                </tbody>
            </table>

            {/* 3. Action Required / Purpose of Routing */}
            <section className="drras-print-section">
                <div className="drras-print-banner">ACTION REQUIRED / PURPOSE OF ROUTING</div>
                <div className="drras-print-purpose-box">
                    <div className="drras-print-purpose-grid">
                        {purposes.options.map((opt) => (
                            <PrintBox
                                key={opt.key}
                                checked={selectedPurposes.has(opt.key)}
                                label={
                                    opt.key === 'other'
                                        ? `Other: ${purposes.otherText || '____________________'}`
                                        : opt.label
                                }
                            />
                        ))}
                    </div>
                    {purposes.executableAction && (
                        <div className="drras-print-sub drras-print-exec-action">
                            Authoritative Workflow Action: <strong>{purposes.executableAction}</strong>
                        </div>
                    )}
                </div>
            </section>

            {/* 4. Routing and Action Information */}
            <section className="drras-print-section">
                <h2 className="drras-print-section-heading">ROUTING AND ACTION INFORMATION</h2>
                <table className="drras-print-grid drras-print-routing-table">
                    <thead>
                        <tr>
                            <th scope="col" style={{ width: '17%' }}>FROM</th>
                            <th scope="col" style={{ width: '12%' }}>DATE / TIME RECEIVED</th>
                            <th scope="col" style={{ width: '13%' }}>TO</th>
                            <th scope="col" style={{ width: '12%' }}>DATE / TIME RELEASED</th>
                            <th scope="col" style={{ width: '32%' }}>ACTION REQUIRED / TAKEN<br />REMARKS / STATUS</th>
                            <th scope="col" style={{ width: '14%' }}>INITIAL / ACTOR</th>
                        </tr>
                    </thead>
                    <tbody>
                        {routingRows.map((row) => (
                            <tr key={row.id}>
                                <td>{row.from}</td>
                                <td>
                                    {row.receivedAt
                                        ? row.receivedAtHasTime === false
                                            ? formatDatePH(row.receivedAt)
                                            : formatDateTimePH(row.receivedAt)
                                        : ''}
                                </td>
                                <td>{row.to}</td>
                                <td>{row.releasedAt ? formatDateTimePH(row.releasedAt) : ''}</td>
                                <td>
                                    <div>
                                        <strong>{humanizeSlug(row.action)}</strong>
                                        {row.status ? ` (${humanizeSlug(row.status)})` : ''}
                                    </div>
                                    {row.remarks && <div className="drras-print-wrap">{row.remarks}</div>}
                                    {row.inOfficeActions.map((act) => (
                                        <div key={act.id} className="drras-print-sub drras-print-wrap">
                                            • {humanizeSlug(act.action)} ({act.actorName}
                                            {act.occurredAt ? `, ${formatDateTimePH(act.occurredAt)}` : ''})
                                            {act.remarks ? `: ${act.remarks}` : ''}
                                        </div>
                                    ))}
                                </td>
                                <td className="drras-print-actor-cell">
                                    <strong>{row.actorInitials}</strong>
                                    <div className="drras-print-sub">{row.actorName}</div>
                                </td>
                            </tr>
                        ))}
                        {Array.from({ length: blankReserveRows }).map((_, idx) => (
                            <tr key={`reserve-${idx}`} className="drras-print-blank-row">
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </section>

            {/* 5. Technical Review */}
            <section className="drras-print-section">
                <h2 className="drras-print-section-heading">TECHNICAL REVIEW</h2>
                <table className="drras-print-grid drras-print-review-table">
                    <tbody>
                        <tr>
                            <th scope="col" className="drras-print-subbanner">FINDINGS / OBSERVATIONS</th>
                        </tr>
                        {technicalReview.findings.length === 0 ? (
                            <tr>
                                <td className="drras-print-muted">No technical findings recorded.</td>
                            </tr>
                        ) : (
                            technicalReview.findings.map((entry) => (
                                <tr key={entry.id}>
                                    <td className="drras-print-wrap">
                                        <strong>{entry.entryNumber}.</strong> {entry.content}
                                        <div className="drras-print-sub">
                                            Recorded by {entry.actorName}
                                            {entry.actorPosition ? `, ${entry.actorPosition}` : ''}
                                            {entry.departmentName ? ` (${entry.departmentName})` : ''}
                                            {entry.createdAt ? ` · ${formatDateTimePH(entry.createdAt)}` : ''}
                                            {entry.document ? ` · Ref: ${entry.document.name}` : ''}
                                        </div>
                                    </td>
                                </tr>
                            ))
                        )}
                        <tr>
                            <th scope="col" className="drras-print-subbanner">RECOMMENDATIONS / REQUIRED NEXT ACTION</th>
                        </tr>
                        {technicalReview.recommendations.length === 0 ? (
                            <tr>
                                <td className="drras-print-muted">No recommendations recorded.</td>
                            </tr>
                        ) : (
                            technicalReview.recommendations.map((entry) => (
                                <tr key={entry.id}>
                                    <td className="drras-print-wrap">
                                        <strong>{entry.entryNumber}.</strong> {entry.content}
                                        {entry.proposedNextTarget && (
                                            <div className="drras-print-sub">
                                                Proposed next office / party (advisory): {entry.proposedNextTarget}
                                            </div>
                                        )}
                                        <div className="drras-print-sub">
                                            Recorded by {entry.actorName}
                                            {entry.actorPosition ? `, ${entry.actorPosition}` : ''}
                                            {entry.departmentName ? ` (${entry.departmentName})` : ''}
                                            {entry.createdAt ? ` · ${formatDateTimePH(entry.createdAt)}` : ''}
                                        </div>
                                    </td>
                                </tr>
                            ))
                        )}
                    </tbody>
                </table>
            </section>

            {/* 6. Final Disposition Sign-Off Footer (never orphaned) */}
            <footer className="drras-print-signoff">
                <table className="drras-print-grid drras-print-signoff-table">
                    <thead>
                        <tr>
                            <th scope="col" style={{ width: '33.33%' }}>PREPARED / REVIEWED BY</th>
                            <th scope="col" style={{ width: '33.33%' }}>RECOMMENDED BY</th>
                            <th scope="col" style={{ width: '33.34%' }}>ACTION / APPROVAL</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>
                                <PrintSignOffCell
                                    attr={disposition.reviewed ?? disposition.prepared}
                                    emptyText="Not recorded"
                                />
                                {disposition.reviewed && disposition.prepared && (
                                    <div className="drras-print-sub">
                                        Prepared by: {disposition.prepared.name}
                                    </div>
                                )}
                            </td>
                            <td>
                                <PrintSignOffCell
                                    attr={disposition.recommended}
                                    emptyText="No endorsement recorded"
                                />
                            </td>
                            <td>
                                <div className="drras-print-inline-checks drras-print-disposition-checks">
                                    <PrintBox checked={disposition.actionApproval.approvedChecked} label="Approved" />
                                    <PrintBox checked={disposition.actionApproval.disapprovedChecked} label="Disapproved" />
                                    <PrintBox checked={disposition.actionApproval.notedChecked} label="Noted" />
                                </div>
                                <PrintSignOffCell
                                    attr={disposition.actionApproval.decidedBy}
                                    emptyText={`Status: ${disposition.actionApproval.dispositionLabel}`}
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
                <div className="drras-print-footnote">
                    <span>
                        System Ref: {id.systemReference} · Printed: {printedAt} (Asia/Manila)
                    </span>
                    <span>{disposition.electronicAttributionNotice}</span>
                </div>
            </footer>
        </article>
    );
}

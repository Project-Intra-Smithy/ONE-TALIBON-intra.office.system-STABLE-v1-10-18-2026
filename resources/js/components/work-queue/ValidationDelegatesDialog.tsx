import { router, useForm } from '@inertiajs/react';
import { ShieldCheck, Trash2, UserPlus } from 'lucide-react';
import { useState } from 'react';
import Dialog from '../ui/Dialog';
import { FormField } from '../ui';
import { formatDateTimePH } from '../../lib/format';
import type { ValidationDelegatesWorkspace } from './types';

type Props = {
    open: boolean;
    onClose: () => void;
    workspace: ValidationDelegatesWorkspace;
    departmentName: string;
};

export default function ValidationDelegatesDialog({ open, onClose, workspace, departmentName }: Props) {
    const [revokingId, setRevokingId] = useState<number | null>(null);
    const form = useForm<{ user_id: number | ''; notes: string }>({
        user_id: workspace.candidates[0]?.user_id ?? '',
        notes: '',
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        if (!form.data.user_id || form.processing) return;
        form.post('/work-requests/validation-delegates', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('notes');
                form.setData('user_id', '');
            },
        });
    };

    const revoke = (delegateId: number) => {
        if (revokingId !== null) return;
        setRevokingId(delegateId);
        router.delete(`/work-requests/validation-delegates/${delegateId}`, {
            preserveScroll: true,
            onFinish: () => setRevokingId(null),
        });
    };

    return (
        <Dialog
            open={open}
            onClose={onClose}
            title="Alternate Work Request Validators"
            description={`Designate eligible ${departmentName} staff who may independently validate and close outputs when the department head is the output submitter.`}
            variant="drawer-right"
        >
            <div className="space-y-5">
                <div className="rounded-lg border border-[var(--border-default)] bg-[var(--surface-recessed)] p-3.5 text-xs leading-5 text-[var(--ink-secondary)]">
                    <div className="flex items-center gap-1.5 font-semibold text-[var(--ink-primary)]">
                        <ShieldCheck size={14} aria-hidden="true" className="text-[var(--brand-ink)]" />
                        <span>Validation governance</span>
                    </div>
                    <p className="mt-1">
                        Department heads automatically validate colleague-submitted work. Alternate validators cannot self-approve their own submitted output and cannot delegate this authority onward. Transfer, separation, or account suspension revokes designation automatically.
                    </p>
                </div>

                <section aria-labelledby="active-validation-delegates">
                    <h3 id="active-validation-delegates" className="text-xs font-bold uppercase tracking-wider text-[var(--ink-secondary)]">
                        Designated alternates ({workspace.delegates.length})
                    </h3>
                    {workspace.delegates.length === 0 ? (
                        <p className="mt-2 rounded-lg border border-dashed border-[var(--border-default)] p-3 text-sm text-[var(--ink-secondary)]">
                            No alternate validators are currently designated for this office. Outputs submitted by the department head will remain safely pending until an independent validator is available.
                        </p>
                    ) : (
                        <ul className="mt-2 divide-y divide-[var(--border-default)] rounded-lg border border-[var(--border-default)] bg-[var(--surface-card)]">
                            {workspace.delegates.map((delegate) => (
                                <li key={delegate.id} className="flex items-start justify-between gap-3 p-3">
                                    <div className="min-w-0">
                                        <div className="text-sm font-semibold text-[var(--ink-primary)]">{delegate.name}</div>
                                        {delegate.position_title && (
                                            <div className="text-xs text-[var(--ink-secondary)]">{delegate.position_title}</div>
                                        )}
                                        <div className="mt-1 text-xs text-[var(--ink-secondary)]">
                                            Designated {delegate.granted_at ? formatDateTimePH(delegate.granted_at) : '—'}
                                            {delegate.notes ? ` · ${delegate.notes}` : ''}
                                        </div>
                                        {!delegate.is_currently_eligible && (
                                            <div className="mt-1 text-xs font-semibold text-[var(--status-warn-fg)]">
                                                Currently ineligible
                                            </div>
                                        )}
                                    </div>
                                    <button
                                        type="button"
                                        disabled={revokingId === delegate.id}
                                        onClick={() => revoke(delegate.id)}
                                        className="municipal-secondary-button shrink-0 text-xs"
                                    >
                                        <Trash2 size={13} aria-hidden="true" />
                                        <span>{revokingId === delegate.id ? 'Revoking…' : 'Revoke'}</span>
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                <form onSubmit={submit} className="space-y-3 border-t border-[var(--border-default)] pt-4">
                    <h3 className="flex items-center gap-1.5 text-xs font-bold uppercase tracking-wider text-[var(--ink-secondary)]">
                        <UserPlus size={14} aria-hidden="true" />
                        <span>Assign alternate validator</span>
                    </h3>
                    {workspace.candidates.length === 0 ? (
                        <p className="text-sm text-[var(--ink-secondary)]">
                            No additional eligible employees in your department are available to designate.
                        </p>
                    ) : (
                        <>
                            <FormField label="Eligible department employee" htmlFor="wr-val-delegate-user" required error={form.errors.user_id}>
                                <select
                                    id="wr-val-delegate-user"
                                    value={form.data.user_id}
                                    onChange={(e) => form.setData('user_id', e.target.value ? Number(e.target.value) : '')}
                                    className="tcds-input"
                                    required
                                >
                                    <option value="">Select eligible colleague…</option>
                                    {workspace.candidates.map((candidate) => (
                                        <option key={candidate.user_id} value={candidate.user_id}>
                                            {candidate.name}{candidate.position_title ? ` · ${candidate.position_title}` : ''}
                                        </option>
                                    ))}
                                </select>
                            </FormField>
                            <FormField label="Designation note" htmlFor="wr-val-delegate-notes" optional error={form.errors.notes}>
                                <input
                                    id="wr-val-delegate-notes"
                                    type="text"
                                    value={form.data.notes}
                                    onChange={(e) => form.setData('notes', e.target.value)}
                                    placeholder="e.g., Designated officer-in-charge for peer validation"
                                    className="tcds-input"
                                    maxLength={500}
                                />
                            </FormField>
                            <div className="flex justify-end gap-2 pt-1">
                                <button type="button" onClick={onClose} className="municipal-secondary-button">
                                    Close
                                </button>
                                <button
                                    type="submit"
                                    disabled={form.processing || !form.data.user_id}
                                    className="municipal-primary-button disabled:opacity-50"
                                >
                                    Assign Alternate
                                </button>
                            </div>
                        </>
                    )}
                </form>
            </div>
        </Dialog>
    );
}

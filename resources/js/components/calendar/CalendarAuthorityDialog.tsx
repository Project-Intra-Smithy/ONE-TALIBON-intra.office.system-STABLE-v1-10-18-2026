import { router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Button, Dialog, StatusBadge } from '../ui';
import type { CalendarDelegations, CalendarPermissions } from '../../pages/Calendar/Index';

export default function CalendarAuthorityDialog({
    open,
    permissions,
    delegations,
    onClose,
}: {
    open: boolean;
    permissions: CalendarPermissions;
    delegations: CalendarDelegations;
    onClose: () => void;
}) {
    const [officeUserId, setOfficeUserId] = useState('');
    const [municipalUserId, setMunicipalUserId] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const grant = (e: FormEvent, authorityType: 'department_manager' | 'municipality_publisher', userId: string) => {
        e.preventDefault();
        setError(null);
        if (!userId) {
            setError('Select an eligible employee first.');
            return;
        }
        setBusy(true);
        router.post(
            '/calendar/authorities',
            { authority_type: authorityType, user_id: Number(userId) },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setBusy(false);
                    if (authorityType === 'department_manager') setOfficeUserId('');
                    else setMunicipalUserId('');
                },
                onError: (errors) => {
                    setBusy(false);
                    setError(Object.values(errors)[0] || 'Unable to grant calendar authority.');
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    const revoke = (authorityId: number) => {
        setError(null);
        setBusy(true);
        router.delete(`/calendar/authorities/${authorityId}`, {
            preserveScroll: true,
            onError: (errors) => {
                setBusy(false);
                setError(Object.values(errors)[0] || 'Unable to revoke calendar authority.');
            },
            onFinish: () => setBusy(false),
        });
    };

    return (
        <Dialog
            open={open}
            onClose={onClose}
            title="Calendar Management Access"
            description="Designations are scoped, revocable, and recorded in the audit log."
            footer={
                <div className="flex justify-end">
                    <Button variant="secondary" type="button" onClick={onClose}>
                        Close
                    </Button>
                </div>
            }
        >
            <div className="space-y-5 text-sm">
                {error && (
                    <div role="alert" className="rounded-lg border border-rose-300 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-900">
                        {error}
                    </div>
                )}

                {permissions.can_delegate_office && (
                    <section aria-label="Department calendar managers" className="space-y-3">
                        <h3 className="text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">
                            My Office Calendar Managers
                        </h3>
                        {delegations.office_managers.length > 0 ? (
                            <ul className="divide-y divide-slate-200 rounded-lg border border-slate-200 dark:divide-slate-700 dark:border-slate-700">
                                {delegations.office_managers.map((item) => (
                                    <li key={item.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2.5">
                                        <div>
                                            <div className="font-semibold text-[var(--ink-primary)]">{item.name}</div>
                                            {item.position_title && (
                                                <div className="text-xs text-[var(--ink-secondary)]">{item.position_title}</div>
                                            )}
                                            {!item.is_currently_eligible && (
                                                <div className="mt-1">
                                                    <StatusBadge tone="warn">Inactive / Transferred — Authority Suspended</StatusBadge>
                                                </div>
                                            )}
                                        </div>
                                        <Button
                                            variant="secondary"
                                            type="button"
                                            disabled={busy}
                                            onClick={() => revoke(item.id)}
                                        >
                                            Revoke
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <p className="text-xs text-[var(--ink-secondary)]">
                                No designated office calendar managers yet. Only you (as department head) currently manage office events.
                            </p>
                        )}

                        {delegations.office_candidates.length > 0 && (
                            <form
                                onSubmit={(e) => grant(e, 'department_manager', officeUserId)}
                                className="flex flex-col gap-2 sm:flex-row"
                            >
                                <select
                                    aria-label="Select office employee to designate"
                                    value={officeUserId}
                                    onChange={(e) => setOfficeUserId(e.target.value)}
                                    className="min-h-[44px] flex-1 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100"
                                >
                                    <option value="">Select eligible office personnel…</option>
                                    {delegations.office_candidates.map((candidate) => (
                                        <option key={candidate.user_id} value={candidate.user_id}>
                                            {candidate.name}
                                            {candidate.position_title ? ` — ${candidate.position_title}` : ''}
                                        </option>
                                    ))}
                                </select>
                                <Button variant="primary" type="submit" disabled={busy || !officeUserId}>
                                    Designate
                                </Button>
                            </form>
                        )}
                    </section>
                )}

                {permissions.can_delegate_municipality && (
                    <section aria-label="Municipal calendar publishers" className="space-y-3">
                        <h3 className="text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">
                            Municipal Calendar Publishers
                        </h3>
                        {delegations.municipal_publishers.length > 0 ? (
                            <ul className="divide-y divide-slate-200 rounded-lg border border-slate-200 dark:divide-slate-700 dark:border-slate-700">
                                {delegations.municipal_publishers.map((item) => (
                                    <li key={item.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2.5">
                                        <div>
                                            <div className="font-semibold text-[var(--ink-primary)]">{item.name}</div>
                                            {item.department && (
                                                <div className="text-xs text-[var(--ink-secondary)]">{item.department}</div>
                                            )}
                                            {!item.is_currently_eligible && (
                                                <div className="mt-1">
                                                    <StatusBadge tone="warn">Ineligible — Authority Suspended</StatusBadge>
                                                </div>
                                            )}
                                        </div>
                                        <Button
                                            variant="secondary"
                                            type="button"
                                            disabled={busy}
                                            onClick={() => revoke(item.id)}
                                        >
                                            Revoke
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <p className="text-xs text-[var(--ink-secondary)]">
                                No designated municipal calendar publishers yet.
                            </p>
                        )}

                        {delegations.municipal_candidates.length > 0 && (
                            <form
                                onSubmit={(e) => grant(e, 'municipality_publisher', municipalUserId)}
                                className="flex flex-col gap-2 sm:flex-row"
                            >
                                <select
                                    aria-label="Select employee to designate as municipal publisher"
                                    value={municipalUserId}
                                    onChange={(e) => setMunicipalUserId(e.target.value)}
                                    className="min-h-[44px] flex-1 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100"
                                >
                                    <option value="">Select eligible municipal employee…</option>
                                    {delegations.municipal_candidates.map((candidate) => (
                                        <option key={candidate.user_id} value={candidate.user_id}>
                                            {candidate.name}
                                            {candidate.department ? ` (${candidate.department})` : ''}
                                        </option>
                                    ))}
                                </select>
                                <Button variant="primary" type="submit" disabled={busy || !municipalUserId}>
                                    Designate
                                </Button>
                            </form>
                        )}
                    </section>
                )}
            </div>
        </Dialog>
    );
}

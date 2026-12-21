import { router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Button, Dialog, StatusBadge } from '../ui';
import type {
    CalendarDelegations,
    CalendarGlobalAssignment,
    CalendarPermissions,
} from '../../pages/Calendar/Index';

export default function CalendarAuthorityDialog({
    open,
    permissions,
    delegations,
    globalAssignment,
    onClose,
}: {
    open: boolean;
    permissions: CalendarPermissions;
    delegations: CalendarDelegations;
    globalAssignment?: CalendarGlobalAssignment | null;
    onClose: () => void;
}) {
    const [officeUserId, setOfficeUserId] = useState('');
    const [municipalUserId, setMunicipalUserId] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const canOffice = permissions.can_delegate_office;
    const canMunicipal = Boolean(permissions.can_admin_global_assignments && globalAssignment?.enabled);

    if (!canOffice && !canMunicipal) {
        return null;
    }

    const grantOffice = (e: FormEvent) => {
        e.preventDefault();
        setError(null);
        if (!officeUserId) {
            setError('Select an eligible office employee first.');
            return;
        }
        setBusy(true);
        router.post(
            '/calendar/authorities',
            { authority_type: 'department_manager', user_id: Number(officeUserId), return_to: 'calendar' },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setBusy(false);
                    setOfficeUserId('');
                },
                onError: (errors) => {
                    setBusy(false);
                    setError(Object.values(errors)[0] || 'Unable to assign office calendar manager.');
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    const grantMunicipal = (e: FormEvent) => {
        e.preventDefault();
        setError(null);
        if (!municipalUserId) {
            setError('Select an eligible municipal employee first.');
            return;
        }
        setBusy(true);
        router.post(
            '/calendar/authorities',
            { authority_type: 'municipality_publisher', user_id: Number(municipalUserId), return_to: 'calendar' },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setBusy(false);
                    setMunicipalUserId('');
                },
                onError: (errors) => {
                    setBusy(false);
                    setError(Object.values(errors)[0] || 'Unable to assign municipal calendar publisher.');
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    const revoke = (authorityId: number) => {
        setError(null);
        setBusy(true);
        router.delete(`/calendar/authorities/${authorityId}`, {
            data: { return_to: 'calendar' },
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
            title={canOffice && !canMunicipal ? 'Office Calendar Access' : 'Calendar Access Management'}
            description="Designate eligible employees to create and manage calendar events. Every grant and revocation is automatically audited."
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

                {canOffice && (
                    <section aria-label="Department calendar managers" className="space-y-3">
                        <div>
                            <h3 className="text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">
                                Office Calendar Managers
                            </h3>
                            <p className="mt-0.5 text-xs text-[var(--ink-secondary)]">
                                As department head, you automatically manage your office calendar. Designate colleagues in your office to help schedule and update office events.
                            </p>
                        </div>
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
                                                    <StatusBadge tone="warn">Ineligible — Authority Ended</StatusBadge>
                                                </div>
                                            )}
                                        </div>
                                        <Button variant="secondary" type="button" disabled={busy} onClick={() => revoke(item.id)}>
                                            Revoke
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <p className="text-xs text-[var(--ink-secondary)]">
                                No additional office calendar managers assigned yet.
                            </p>
                        )}

                        {delegations.office_candidates.length > 0 ? (
                            <form onSubmit={grantOffice} className="flex flex-col gap-2 sm:flex-row">
                                <select
                                    aria-label="Select office employee to designate"
                                    value={officeUserId}
                                    onChange={(e) => setOfficeUserId(e.target.value)}
                                    className="tcds-input min-h-[44px] flex-1"
                                >
                                    <option value="">Select eligible office employee…</option>
                                    {delegations.office_candidates.map((candidate) => (
                                        <option key={candidate.user_id} value={candidate.user_id}>
                                            {candidate.name}
                                            {candidate.position_title ? ` — ${candidate.position_title}` : ''}
                                        </option>
                                    ))}
                                </select>
                                <Button variant="primary" type="submit" disabled={busy || !officeUserId}>
                                    Assign
                                </Button>
                            </form>
                        ) : (
                            <p className="text-xs text-[var(--ink-secondary)]">
                                No additional active office employees are available to assign.
                            </p>
                        )}
                    </section>
                )}

                {canMunicipal && globalAssignment && (
                    <section aria-label="Municipal calendar publishers" className="space-y-3 border-t border-[var(--border-default)] pt-4 first:border-t-0 first:pt-0">
                        <div>
                            <h3 className="text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">
                                Municipal Calendar Publishers
                            </h3>
                            <p className="mt-0.5 text-xs text-[var(--ink-secondary)]">
                                Designate eligible employees who can publish and update Municipal Calendar events visible to all offices.
                            </p>
                        </div>
                        {globalAssignment.publishers.length > 0 ? (
                            <ul className="divide-y divide-slate-200 rounded-lg border border-slate-200 dark:divide-slate-700 dark:border-slate-700">
                                {globalAssignment.publishers.map((pub) => (
                                    <li key={pub.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2.5">
                                        <div>
                                            <div className="font-semibold text-[var(--ink-primary)]">{pub.name}</div>
                                            <div className="text-xs text-[var(--ink-secondary)]">
                                                {[pub.department, pub.position_title].filter(Boolean).join(' · ') || 'Active employee'}
                                            </div>
                                            {pub.authorization_reference && (
                                                <div className="mt-0.5 font-mono text-[11px] text-[var(--ink-tertiary)]">
                                                    Historical ref: {pub.authorization_reference}
                                                </div>
                                            )}
                                        </div>
                                        <Button variant="secondary" type="button" disabled={busy} onClick={() => revoke(pub.id)}>
                                            Revoke
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <p className="text-xs text-[var(--ink-secondary)]">
                                No municipal calendar publishers assigned yet.
                            </p>
                        )}

                        {globalAssignment.candidates.length > 0 ? (
                            <form onSubmit={grantMunicipal} className="flex flex-col gap-2 sm:flex-row">
                                <select
                                    aria-label="Select employee for municipal calendar publishing"
                                    value={municipalUserId}
                                    onChange={(e) => setMunicipalUserId(e.target.value)}
                                    className="tcds-input min-h-[44px] flex-1"
                                >
                                    <option value="">Select eligible municipal employee…</option>
                                    {globalAssignment.candidates.map((candidate) => (
                                        <option key={candidate.user_id} value={candidate.user_id}>
                                            {candidate.name}
                                            {candidate.department ? ` (${candidate.department})` : ''}
                                        </option>
                                    ))}
                                </select>
                                <Button variant="primary" type="submit" disabled={busy || !municipalUserId}>
                                    Assign
                                </Button>
                            </form>
                        ) : (
                            <p className="text-xs text-[var(--ink-secondary)]">
                                No additional active employees are available to assign.
                            </p>
                        )}
                    </section>
                )}
            </div>
        </Dialog>
    );
}

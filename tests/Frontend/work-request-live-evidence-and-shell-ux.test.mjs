import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import ts from 'typescript';

const dir = path.dirname(fileURLToPath(import.meta.url));
const read = (relativePath) => fs.readFileSync(path.join(dir, relativePath), 'utf8');

function loadTransactionLiveHelpers() {
    const showPage = read('../../resources/js/pages/Transactions/Show.tsx');
    const start = showPage.indexOf('export function createLiveEvidenceReconciler');
    const end = showPage.indexOf('function isValidEvidencePayload');
    assert.ok(start > -1 && end > start, 'Expected createLiveEvidenceReconciler and createTransactionLiveLifecycle in Show.tsx');
    const slice = showPage.slice(start, end).replace(/^export function /gm, 'function ');
    const js = ts.transpileModule(slice, {
        compilerOptions: {
            target: ts.ScriptTarget.ES2022,
            module: ts.ModuleKind.ESNext,
        },
    }).outputText;
    const factory = new Function(`${js}\nreturn { createLiveEvidenceReconciler, createTransactionLiveLifecycle };`);
    return factory();
}

test('Transactions/Show refreshes authorized evidence via dedicated JSON endpoint on live event arrival without router.reload', () => {
    const showPage = read('../../resources/js/pages/Transactions/Show.tsx');

    assert.doesNotMatch(showPage, /router\.reload/);
    assert.match(showPage, /createTransactionLiveLifecycle\(/);
    assert.match(showPage, /createLiveEvidenceReconciler\(/);
    assert.match(showPage, /fetch\(`\/transactions\/\$\{transactionId\}\/evidence`/);
    assert.match(showPage, /!form\.processing && liveState !== 'expired'/);
    assert.match(showPage, /const liveLifecycleActive: boolean = liveState !== 'expired';/);
    assert.match(showPage, /hasWorkflowActions && liveLifecycleActive/);
    assert.match(showPage, /data-lifecycle-state="expired"/);
    assert.match(showPage, /Workflow &amp; completion evidence/);
    assert.match(showPage, /evidenceState\.record\.length === 0 && workflowEventEvidence\.length === 0/);
});

test('Live evidence reconciler retries failed refreshes, catches up overlapping arrivals, preserves idle efficiency, and honors expiry/reset', async () => {
    const { createLiveEvidenceReconciler } = loadTransactionLiveHelpers();

    // 1. Idle polling makes zero evidence fetches; failed refresh retries on next poll even with no new events.
    let calls = 0;
    const applied = [];
    let staleCount = 0;
    let syncedCount = 0;
    let expiredCount = 0;

    const r1 = createLiveEvidenceReconciler({
        initialTransactionId: 42,
        initialMaxEventId: 4,
        fetchEvidence: async () => {
            calls += 1;
            if (calls === 1) {
                return { status: 'error' };
            }
            if (calls === 2) {
                throw new Error('transient network failure');
            }
            return { status: 'ok', payload: { record: [], events: { 5: [{ id: 1, title: 'v1.pdf' }] } } };
        },
        onApply: (payload) => applied.push(payload),
        onStale: () => {
            staleCount += 1;
        },
        onExpired: () => {
            expiredCount += 1;
        },
        onSynced: () => {
            syncedCount += 1;
        },
    });

    await r1.reconcile(42);
    assert.equal(calls, 0, 'Idle poll with no new events must not fetch evidence');

    r1.noteLatestEvent(5);
    await r1.reconcile(42);
    assert.equal(calls, 1);
    assert.equal(staleCount, 1);
    assert.equal(r1.getState().syncedEventId, 4, 'Failed HTTP refresh must keep synced watermark behind latest');

    await r1.reconcile(42);
    assert.equal(calls, 2);
    assert.equal(staleCount, 2);
    assert.equal(r1.getState().syncedEventId, 4, 'Thrown network failure must keep synced watermark behind latest');

    await r1.reconcile(42);
    assert.equal(calls, 3);
    assert.equal(applied.length, 1);
    assert.equal(syncedCount, 1);
    assert.equal(r1.getState().syncedEventId, 5);

    await r1.reconcile(42);
    assert.equal(calls, 3, 'Once reconciled, subsequent idle polls must make zero evidence fetches');

    // 2. Overlapping event arrival while refresh #1 is in flight immediately catches up with refresh #2.
    const resolvers = [];
    const overlapApplied = [];
    let overlapCalls = 0;
    const r2 = createLiveEvidenceReconciler({
        initialTransactionId: 99,
        initialMaxEventId: 4,
        fetchEvidence: () => {
            overlapCalls += 1;
            return new Promise((resolve) => {
                resolvers.push(resolve);
            });
        },
        onApply: (payload) => overlapApplied.push(payload),
        onStale: () => {},
        onExpired: () => {},
    });

    r2.noteLatestEvent(5);
    const firstSync = r2.reconcile(99);
    assert.equal(overlapCalls, 1);
    assert.equal(r2.getState().inFlight, true);

    // Event 6 arrives while Event 5 fetch is still in flight; reconcile() must not stack a duplicate concurrent request.
    r2.noteLatestEvent(6);
    await r2.reconcile(99);
    assert.equal(overlapCalls, 1);

    // Resolve fetch #1 (snapshot only through event 5) -> must immediately trigger catch-up fetch #2 for event 6!
    resolvers[0]({ status: 'ok', payload: { record: [], events: { 5: [{ id: 1, title: 'v1.pdf' }] } } });
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(overlapCalls, 2, 'Overlapping newer event must trigger immediate catch-up evidence fetch');

    resolvers[1]({ status: 'ok', payload: { record: [], events: { 5: [{ id: 1, title: 'v1.pdf' }], 6: [{ id: 2, title: 'work-request-completion.pdf' }] } } });
    await firstSync;
    assert.equal(overlapApplied.length, 2);
    assert.equal(r2.getState().syncedEventId, 6);
    assert.ok(overlapApplied[1].events[6], 'Latest completion evidence must be applied');

    await r2.reconcile(99);
    assert.equal(overlapCalls, 2, 'No extra fetch once overlapping events are reconciled');

    // 3. Reset on transaction switch aborts in-flight fetch and ignores stale settlement; auth expiry stops retries.
    let aborted = false;
    let staleApplied = 0;
    let resolveLate;
    const r3 = createLiveEvidenceReconciler({
        initialTransactionId: 100,
        initialMaxEventId: 1,
        fetchEvidence: (_txId, signal) => {
            signal.addEventListener('abort', () => {
                aborted = true;
            });
            return new Promise((resolve) => {
                resolveLate = resolve;
            });
        },
        onApply: () => {
            staleApplied += 1;
        },
        onStale: () => {},
        onExpired: () => {
            expiredCount += 1;
        },
    });

    r3.noteLatestEvent(2);
    const lateSync = r3.reconcile(100);
    r3.reset(200, 10);
    assert.equal(aborted, true, 'Transaction reset must abort in-flight evidence fetch');
    resolveLate({ status: 'ok', payload: { record: [], events: {} } });
    await lateSync;
    assert.equal(staleApplied, 0, 'Late settlement from aborted prior transaction must never overwrite state');

    let expCalls = 0;
    const r4 = createLiveEvidenceReconciler({
        initialTransactionId: 300,
        initialMaxEventId: 1,
        fetchEvidence: async () => {
            expCalls += 1;
            return { status: 'expired' };
        },
        onApply: () => {},
        onStale: () => {},
        onExpired: () => {
            expiredCount += 1;
        },
    });
    r4.noteLatestEvent(2);
    await r4.reconcile(300);
    await r4.reconcile(300);
    assert.equal(expCalls, 1, 'Expired auth status must stop subsequent evidence retries');
    assert.equal(expiredCount, 1);
});

test('Transaction live lifecycle treats authorization expiry as dominant across polling and evidence reconciliation, cancels obsolete work, suppresses stale settlements, and recovers only on authenticated reset', async () => {
    const { createTransactionLiveLifecycle } = loadTransactionLiveHelpers();

    const makeLivePayload = (eventIds) => ({
        transaction: {
            status: 'for_acceptance',
            current_department: { id: 2, code: 'MPDO', name: 'Planning' },
        },
        accountability: { dueState: 'on_track', timeInCurrentOffice: '1 minute' },
        permissions: { canTransition: true, canMayorDecision: false, canAssign: true, canClose: true },
        assignableEmployees: [],
        events: eventIds.map((id) => ({
            id,
            action: 'submit_output',
            created_at: '2026-12-15T00:00:00+08:00',
            actor: { name: 'Engineering Head' },
        })),
    });

    // Scenario A: /live expires (401/403/419) while /evidence is in flight -> cancels /evidence, suppresses late settlement, blocks further polls.
    let evidenceAbortedA = false;
    let resolveLateEvidenceA;
    let liveCallsA = 0;
    let evidenceCallsA = 0;
    const statesA = [];
    const appliedLiveA = [];
    const appliedEvidenceA = [];

    const lcA = createTransactionLiveLifecycle({
        initialTransactionId: 10,
        initialMaxEventId: 1,
        fetchLive: async () => {
            liveCallsA += 1;
            if (liveCallsA === 1) {
                return { status: 'ok', payload: makeLivePayload([2]) };
            }
            return { status: 'expired' };
        },
        fetchEvidence: (_txId, signal) => {
            evidenceCallsA += 1;
            signal.addEventListener('abort', () => {
                evidenceAbortedA = true;
            });
            return new Promise((resolve) => {
                resolveLateEvidenceA = resolve;
            });
        },
        onApplyLive: (payload) => appliedLiveA.push(payload),
        onApplyEvidence: (payload) => appliedEvidenceA.push(payload),
        onLiveStateChange: (state) => statesA.push(state),
    });

    await lcA.pollLive(10);
    assert.equal(liveCallsA, 1);
    assert.equal(evidenceCallsA, 1);
    assert.equal(lcA.getState().evidenceInFlight, true);

    await lcA.pollLive(10);
    assert.equal(liveCallsA, 2);
    assert.equal(evidenceAbortedA, true, '/live expiry must immediately abort in-flight /evidence fetch');
    assert.equal(lcA.getState().liveState, 'expired');
    assert.equal(lcA.getState().expired, true);

    // Late resolution from aborted /evidence (even 200 ok or 500 error) must be suppressed completely.
    resolveLateEvidenceA({ status: 'ok', payload: { record: [{ id: 99 }], events: {} } });
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(appliedEvidenceA.length, 0, 'Late /evidence payload after /live expiry must never apply');
    assert.equal(lcA.getState().liveState, 'expired', 'Late /evidence settlement must never overwrite expired state');

    // Further poll attempts while expired must be no-ops.
    await lcA.pollLive(10);
    assert.equal(liveCallsA, 2, 'Expired lifecycle must not issue additional /live fetches');
    assert.equal(evidenceCallsA, 1, 'Expired lifecycle must not issue additional /evidence fetches');

    // Scenario B: /evidence expires (401/403/419) while a newer /live poll is in flight -> aborts /live, suppresses late 200/error settlement.
    let liveAbortedB = false;
    let resolveLive2B;
    let resolveEvidence1B;
    let liveCallsB = 0;
    const appliedLiveB = [];
    const statesB = [];

    const lcB = createTransactionLiveLifecycle({
        initialTransactionId: 20,
        initialMaxEventId: 1,
        fetchLive: (_txId, _after, signal) => {
            liveCallsB += 1;
            if (liveCallsB === 1) {
                return Promise.resolve({ status: 'ok', payload: makeLivePayload([2]) });
            }
            signal.addEventListener('abort', () => {
                liveAbortedB = true;
            });
            return new Promise((resolve) => {
                resolveLive2B = resolve;
            });
        },
        fetchEvidence: () =>
            new Promise((resolve) => {
                resolveEvidence1B = resolve;
            }),
        onApplyLive: (payload) => appliedLiveB.push(payload),
        onApplyEvidence: () => {},
        onLiveStateChange: (state) => statesB.push(state),
    });

    await lcB.pollLive(20);
    assert.equal(appliedLiveB.length, 1);
    const live2Promise = lcB.pollLive(20);
    assert.equal(lcB.getState().pollInFlight, true);

    // /evidence returns expired while /live #2 is still in flight.
    resolveEvidence1B({ status: 'expired' });
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(liveAbortedB, true, '/evidence expiry must immediately abort in-flight /live fetch');
    assert.equal(lcB.getState().liveState, 'expired');

    // Even if /live #2 settles late with 200 ok (idle, no new events), it must NOT overwrite expired -> current or apply state.
    resolveLive2B({ status: 'ok', payload: makeLivePayload([]) });
    await live2Promise;
    assert.equal(appliedLiveB.length, 1, 'Late /live settlement after /evidence expiry must be suppressed');
    assert.equal(lcB.getState().liveState, 'expired', 'Late /live 200 must never clear expired state');

    // Subsequent poll while expired is blocked.
    await lcB.pollLive(20);
    assert.equal(liveCallsB, 2);

    // Scenario C: Authenticated reset clears expiry, suppresses late pre-reset expiry settlement, and resumes normal idle-efficient polling.
    let liveCallsC = 0;
    let evidenceCallsC = 0;
    let resolvePreResetLiveC;
    let preResetAbortedC = false;
    const statesC = [];

    const lcC = createTransactionLiveLifecycle({
        initialTransactionId: 30,
        initialMaxEventId: 5,
        fetchLive: (_txId, _after, signal) => {
            liveCallsC += 1;
            if (liveCallsC === 1) {
                signal.addEventListener('abort', () => {
                    preResetAbortedC = true;
                });
                return new Promise((resolve) => {
                    resolvePreResetLiveC = resolve;
                });
            }
            return Promise.resolve({ status: 'ok', payload: makeLivePayload([]) });
        },
        fetchEvidence: async () => {
            evidenceCallsC += 1;
            return { status: 'ok', payload: { record: [], events: {} } };
        },
        onApplyLive: () => {},
        onApplyEvidence: () => {},
        onLiveStateChange: (state) => statesC.push(state),
    });

    const preResetPoll = lcC.pollLive(30);
    lcC.reset(30, 5);
    assert.equal(preResetAbortedC, true, 'Authenticated reset must abort obsolete in-flight /live fetch');

    // Late pre-reset 401/403/419 must NOT poison the freshly authenticated lifecycle!
    resolvePreResetLiveC({ status: 'expired' });
    await preResetPoll;
    assert.equal(lcC.getState().liveState, 'checking');
    assert.equal(lcC.getState().expired, false);

    // Authenticated poll succeeds -> transitions cleanly to current with zero idle /evidence calls.
    await lcC.pollLive(30);
    assert.equal(lcC.getState().liveState, 'current');
    assert.equal(evidenceCallsC, 0, 'Authenticated idle poll must make zero /evidence fetches');

    // Expire and verify authenticated reset restores polling cleanly.
    lcC.expire();
    assert.equal(lcC.getState().liveState, 'expired');
    lcC.reset(30, 5);
    assert.equal(lcC.getState().liveState, 'checking');
    assert.equal(lcC.getState().expired, false);
    await lcC.pollLive(30);
    assert.equal(lcC.getState().liveState, 'current');
});

test('Transactions/Index renders Work Overview previews on bare /transactions and never advertises Assign on terminal work requests', () => {
    const indexPage = read('../../resources/js/pages/Transactions/Index.tsx');

    assert.match(indexPage, /const TERMINAL_WORK_STATUSES = new Set\(\['closed', 'completed'/);
    assert.match(indexPage, /isTerminal \|\| item\.assignedEmployee \? 'Open' : 'Assign'/);
    assert.match(indexPage, /overview\?: WorkOverview;/);
    assert.match(indexPage, /const currentView = filters\.view \|\| 'overview';/);
    assert.match(indexPage, /currentView === 'overview'/);
    assert.match(indexPage, /overviewSections\.map/);
});

test('AppLayout polls notifications every 10s, visually distinguishes unread items, and marks clicked items read', () => {
    const appLayout = read('../../resources/js/layouts/AppLayout.tsx');

    assert.match(appLayout, /\}, 10000, Boolean\(user\?\.id\)\);/);
    assert.match(appLayout, /const \[unreadWorkflowKeys, setUnreadWorkflowKeys\] = useState<string\[\]>\(\[\]\);/);
    assert.match(appLayout, /data-notification-unread=\{isUnread \? 'true' : undefined\}/);
    assert.match(appLayout, /const markNotificationRead = \(notification: LiveNotification\) =>/);
    assert.match(appLayout, /fetch\(notification\.read_url/);
});

test('Reports/Index formats ISO timestamps for display while preserving shell access for authorized roles', () => {
    const reportsPage = read('../../resources/js/pages/Reports/Index.tsx');
    const commandPalette = read('../../resources/js/components/shell/CommandPalette.tsx');
    const portalTools = read('../../resources/js/components/shell/PortalTools.tsx');
    const appLayout = read('../../resources/js/layouts/AppLayout.tsx');

    assert.match(reportsPage, /formatDateTimePH/);
    assert.match(reportsPage, /ISO_DATE_TIME_PATTERN\.test\(value\)/);

    assert.match(commandPalette, /canViewReports = false/);
    assert.match(commandPalette, /label: 'Operational Reports'/);
    assert.match(portalTools, /canViewReports = false/);
    assert.match(portalTools, /href: '\/reports', label: 'Operational Reports'/);
    assert.match(portalTools, /line-clamp-2/);
    assert.match(appLayout, /<PortalLauncher groups=\{navigationGroups\} canViewReports=\{canViewReports\} \/>/);
    assert.match(appLayout, /canViewReports=\{canViewReports\}/);
});

test('Dashboard greeting strips leading bracketed prefixes and PlanningMaps humanizes disclosure and scale copy', () => {
    const dashboard = read('../../resources/js/pages/Dashboard.tsx');
    const planningMaps = read('../../resources/js/pages/PlanningMaps/Index.tsx');

    assert.match(dashboard, /\.replace\(\/\^\(\?:\\\[\[\^\\\]\]\+\\\]\\s\*\)\+\/, ''\)/);
    assert.match(planningMaps, /data-provenance-status="awaiting_official_gis"/);
    assert.match(planningMaps, /Spatial Reference Disclosure \(Awaiting Official GIS\):/);
    assert.match(planningMaps, /expandedRefPlate\.scale === expandedRefPlate\.crs/);
});

test('Transactions/Show supports D01 receiving output submission and originating-office acceptance/revision controls', () => {
    const showPage = read('../../resources/js/pages/Transactions/Show.tsx');
    const formatLib = read('../../resources/js/lib/format.ts');

    assert.match(showPage, /canSubmitOutput && tx\.status === 'for_review' && liveState !== 'expired'/);
    assert.match(showPage, /Submit Completed Output/);
    assert.match(showPage, /transition\('submit_output'\)/);
    assert.match(showPage, /tx\.status === 'for_acceptance' && liveState !== 'expired'/);
    assert.match(showPage, /Accept &amp; Close Work Request/);
    assert.match(showPage, /Return for Revision/);
    assert.match(showPage, /transition\('return_for_revision'\)/);
    assert.match(formatLib, /for_acceptance:\s*'For Acceptance'/);
});

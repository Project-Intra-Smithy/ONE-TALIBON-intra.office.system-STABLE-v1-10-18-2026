import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import ts from 'typescript';

const dir = path.dirname(fileURLToPath(import.meta.url));
const read = (relativePath) => fs.readFileSync(path.join(dir, relativePath), 'utf8');

function loadLiveEvidenceReconciler() {
    const showPage = read('../../resources/js/pages/Transactions/Show.tsx');
    const start = showPage.indexOf('export function createLiveEvidenceReconciler');
    const end = showPage.indexOf('function isValidEvidencePayload');
    assert.ok(start > -1 && end > start, 'Expected createLiveEvidenceReconciler in Show.tsx');
    const slice = showPage.slice(start, end).replace(/^export function /m, 'function ');
    const js = ts.transpileModule(slice, {
        compilerOptions: {
            target: ts.ScriptTarget.ES2022,
            module: ts.ModuleKind.ESNext,
        },
    }).outputText;
    const factory = new Function(`${js}\nreturn createLiveEvidenceReconciler;`);
    return factory();
}

test('Transactions/Show refreshes authorized evidence via dedicated JSON endpoint on live event arrival without router.reload', () => {
    const showPage = read('../../resources/js/pages/Transactions/Show.tsx');

    assert.doesNotMatch(showPage, /router\.reload/);
    assert.match(showPage, /createLiveEvidenceReconciler\(/);
    assert.match(showPage, /fetch\(`\/transactions\/\$\{transactionId\}\/evidence`/);
    assert.match(showPage, /Workflow &amp; completion evidence/);
    assert.match(showPage, /evidenceState\.record\.length === 0 && workflowEventEvidence\.length === 0/);
});

test('Live evidence reconciler retries failed refreshes, catches up overlapping arrivals, preserves idle efficiency, and honors expiry/reset', async () => {
    const createLiveEvidenceReconciler = loadLiveEvidenceReconciler();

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

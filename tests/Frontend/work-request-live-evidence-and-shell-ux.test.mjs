import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const dir = path.dirname(fileURLToPath(import.meta.url));
const read = (relativePath) => fs.readFileSync(path.join(dir, relativePath), 'utf8');

test('Transactions/Show refreshes authorized evidence via deduplicated Inertia partial reload and displays workflow & completion attachments consistently', () => {
    const showPage = read('../../resources/js/pages/Transactions/Show.tsx');

    assert.match(showPage, /import \{ Link, router, useForm \} from '@inertiajs\/react';/);
    assert.match(showPage, /const evidenceReloadInFlight = useRef\(false\);/);
    assert.match(showPage, /if \(payload\.events\.length > 0\)\s*\{[\s\S]*?router\.reload\(\{\s*only: \['evidence'\],\s*onFinish:/);
    assert.match(showPage, /Workflow &amp; completion evidence/);
    assert.match(showPage, /evidence\.record\.length === 0 && workflowEventEvidence\.length === 0/);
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

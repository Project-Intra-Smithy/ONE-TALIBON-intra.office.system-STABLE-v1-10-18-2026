import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const dir = path.dirname(fileURLToPath(import.meta.url));
const read = (relativePath) => fs.readFileSync(path.join(dir, relativePath), 'utf8');

test('Transactions/Show refreshes authorized evidence via Inertia partial reload when live events arrive without bloating /live payload', () => {
    const showPage = read('../../resources/js/pages/Transactions/Show.tsx');

    assert.match(showPage, /import \{ Link, router, useForm \} from '@inertiajs\/react';/);
    assert.match(showPage, /if \(payload\.events\.length > 0\)\s*\{[\s\S]*?router\.reload\(\{ only: \['evidence'\] \}\);/);
});

test('Transactions/Index never advertises Assign action on terminal work requests', () => {
    const indexPage = read('../../resources/js/pages/Transactions/Index.tsx');

    assert.match(indexPage, /const isTerminal = \['closed', 'completed'/);
    assert.match(indexPage, /isTerminal \|\| item\.assignedEmployee \? 'Open' : 'Assign'/);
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

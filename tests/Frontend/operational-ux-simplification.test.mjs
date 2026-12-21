import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import {
    describeEffectiveAudience,
    formatConfidentialityLabel,
} from '../../resources/js/components/documents/managedFilesTypes.ts';
import { humanizeSlug } from '../../resources/js/lib/format.ts';

const statusBadgeSource = await readFile(new URL('../../resources/js/components/ui/StatusBadge.tsx', import.meta.url), 'utf8');
const managedWorkspaceSource = await readFile(new URL('../../resources/js/components/documents/ManagedFilesWorkspace.tsx', import.meta.url), 'utf8');

const showSource = await readFile(new URL('../../resources/js/pages/Transactions/Show.tsx', import.meta.url), 'utf8');
const createSource = await readFile(new URL('../../resources/js/pages/Transactions/Create.tsx', import.meta.url), 'utf8');
const indexSource = await readFile(new URL('../../resources/js/pages/Transactions/Index.tsx', import.meta.url), 'utf8');
const pageHeaderSource = await readFile(new URL('../../resources/js/components/ui/PageHeader.tsx', import.meta.url), 'utf8');
const calendarSource = await readFile(new URL('../../resources/js/pages/Calendar/Index.tsx', import.meta.url), 'utf8');

test('Work Request detail page renders authoritative closure guidance, operational notes, and two-step cancellation', () => {
    assert.match(showSource, /data-closure-status-panel="true"/);
    assert.match(showSource, /Who acts next/);
    assert.match(showSource, /Next step/);
    assert.match(showSource, /Record Status \/ Hold Note/);
    assert.match(showSource, /transition\('record_note'\)/);
    assert.match(showSource, /Withdraw \/ Cancel Request/);
    assert.match(showSource, /Confirm Cancellation/);
    assert.match(showSource, /transition\('cancel'\)/);
    assert.match(showSource, /aria-label="Breadcrumb"/);
});

test('Work Request create form warns on unstaffed or technical-only receiving offices and supports optional due date', () => {
    assert.match(createSource, /active_user_count === 0/);
    assert.match(createSource, /MUNICIPAL_ADMIN/);
    assert.match(createSource, /Leave blank to use the standard deadline/);
});

test('Work Request index highlights needs_my_action and provides pagination controls', () => {
    assert.match(indexSource, /view\.key === 'needs_my_action'/);
    assert.match(indexSource, /aria-label="Work Request pages"/);
});

test('Shared PageHeader supports breadcrumbs and Calendar uses unified scheduling header without duplicate schedule dump', () => {
    assert.match(pageHeaderSource, /aria-label="Breadcrumb"/);
    assert.match(calendarSource, /import \{ PageHeader \} from '\.\.\/\.\.\/components\/ui'/);
    assert.doesNotMatch(calendarSource, /aria-label="Calendar schedule"/);
    assert.match(calendarSource, /eventOccursOn\(event, selectedDate, timezone\)/);
});

test('Plain-language formatters and status badge tones cover all operational Work Request and DMS labels', () => {
    assert.equal(humanizeSlug('submitted'), 'New / Submitted');
    assert.equal(humanizeSlug('for_review'), 'In Review');
    assert.equal(humanizeSlug('for_approval'), "For Mayor's Decision");
    assert.equal(humanizeSlug('information_requested'), 'Needs Information');
    assert.equal(humanizeSlug('record_note'), 'Operational Note');
    assert.equal(humanizeSlug('cancelled'), 'Cancelled');

    assert.match(statusBadgeSource, /'completed',\s*'closed',\s*'approved'/);
    assert.match(statusBadgeSource, /'disapproved',\s*'cancelled',\s*'returned'/);
    assert.match(statusBadgeSource, /'in_progress',\s*'routed',\s*'submitted',\s*'for_approval'/);
    assert.match(statusBadgeSource, /'for_review',\s*'for_acceptance',\s*'information_requested'/);

    // Scope-aware DMS effective audience labels must accurately reflect collection scope + confidentiality
    const deptPublic = describeEffectiveAudience('department', 'public', 'MPDO');
    assert.equal(deptPublic.crossOfficeVisible, false);
    assert.equal(deptPublic.managersOnly, false);
    assert.doesNotMatch(deptPublic.badgeLabel, /All Municipal Offices/i);
    assert.doesNotMatch(deptPublic.label, /All Municipal Offices/i);
    assert.match(deptPublic.explanation, /MPDO only/i);

    const deptInternal = describeEffectiveAudience('department', 'internal', 'MPDO');
    assert.equal(deptInternal.crossOfficeVisible, false);
    assert.equal(deptInternal.managersOnly, false);
    assert.equal(formatConfidentialityLabel('internal', 'department', 'MPDO'), 'MPDO Members · Internal');

    const deptRestricted = describeEffectiveAudience('department', 'restricted', 'MPDO');
    assert.equal(deptRestricted.managersOnly, true);
    assert.equal(deptRestricted.crossOfficeVisible, false);
    assert.equal(formatConfidentialityLabel('restricted', 'department', 'MPDO'), 'MPDO Managers Only · Restricted');

    const deptConfidential = describeEffectiveAudience('department', 'confidential', 'MPDO');
    assert.equal(deptConfidential.managersOnly, true);
    assert.equal(deptConfidential.crossOfficeVisible, false);
    assert.equal(formatConfidentialityLabel('confidential', 'department', 'MPDO'), 'MPDO Managers Only · Confidential');

    const muniPublic = describeEffectiveAudience('municipal', 'public', 'MPDO');
    assert.equal(muniPublic.crossOfficeVisible, true);
    assert.equal(muniPublic.managersOnly, false);
    assert.equal(formatConfidentialityLabel('public', 'municipal', 'MPDO'), 'All Municipal Offices · Public');

    const muniInternal = describeEffectiveAudience('municipal', 'internal', 'MPDO');
    assert.equal(muniInternal.crossOfficeVisible, true);
    assert.equal(muniInternal.managersOnly, false);
    assert.doesNotMatch(muniInternal.badgeLabel, /My Office Only/i);
    assert.doesNotMatch(muniInternal.label, /My Office Only/i);
    assert.match(muniInternal.label, /All Municipal Offices/i);
    assert.match(muniInternal.explanation, /all municipal offices/i);

    const muniRestricted = describeEffectiveAudience('municipal', 'restricted', 'MPDO');
    assert.equal(muniRestricted.managersOnly, true);
    assert.equal(muniRestricted.crossOfficeVisible, false);
    assert.equal(formatConfidentialityLabel('restricted', 'municipal', 'MPDO'), 'Municipal Managers Only · Restricted');

    const muniConfidential = describeEffectiveAudience('municipal', 'confidential', 'MPDO');
    assert.equal(muniConfidential.managersOnly, true);
    assert.equal(muniConfidential.crossOfficeVisible, false);
    assert.equal(formatConfidentialityLabel('confidential', 'municipal', 'MPDO'), 'Municipal Managers Only · Confidential');

    assert.match(managedWorkspaceSource, /data-upload-effective-audience="true"/);
    assert.match(managedWorkspaceSource, /data-edit-effective-audience="true"/);
    assert.match(managedWorkspaceSource, /data-document-effective-audience="true"/);
    assert.doesNotMatch(managedWorkspaceSource, /My Office Only/);
});

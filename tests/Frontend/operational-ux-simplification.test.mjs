import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { formatConfidentialityLabel } from '../../resources/js/components/documents/managedFilesTypes.ts';
import { humanizeSlug } from '../../resources/js/lib/format.ts';

const statusBadgeSource = await readFile(new URL('../../resources/js/components/ui/StatusBadge.tsx', import.meta.url), 'utf8');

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

    assert.equal(formatConfidentialityLabel('public'), 'All Municipal Offices');
    assert.equal(formatConfidentialityLabel('internal'), 'My Office Only');
    assert.equal(formatConfidentialityLabel('restricted'), 'Managers Only');
    assert.equal(formatConfidentialityLabel('confidential'), 'Strictly Confidential');
});

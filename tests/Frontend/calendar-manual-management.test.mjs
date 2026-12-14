import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const indexSource = await readFile(new URL('../../resources/js/pages/Calendar/Index.tsx', import.meta.url), 'utf8');
const dialogSource = await readFile(new URL('../../resources/js/components/calendar/CalendarManualEventDialog.tsx', import.meta.url), 'utf8');
const authoritySource = await readFile(new URL('../../resources/js/components/calendar/CalendarAuthorityDialog.tsx', import.meta.url), 'utf8');
const detailsSource = await readFile(new URL('../../resources/js/components/calendar/CalendarEventDetails.tsx', import.meta.url), 'utf8');

test('calendar workspace exposes independent municipality, office, and personal filters', () => {
    assert.match(indexSource, /key:\s*'municipality'/);
    assert.match(indexSource, /key:\s*'office'/);
    assert.match(indexSource, /key:\s*'personal'/);
    assert.match(indexSource, /toggleFilter/);
    assert.match(indexSource, /filteredEvents/);
});

test('calendar create, edit, cancel, and delegation controls are gated on server permissions', () => {
    assert.match(indexSource, /canCreateAny\s*=\s*permissions\.enabled/);
    assert.match(indexSource, /canDelegateAny\s*=\s*permissions\.enabled/);
    assert.match(detailsSource, /event\?\.can_manage\s*&&\s*onEdit/);
    assert.match(detailsSource, /event\?\.can_manage\s*&&\s*onCancelEvent/);
    assert.match(detailsSource, /Confirm Cancellation/);
});

test('manual event dialog serializes Asia/Manila offsets and optimistic concurrency token', () => {
    assert.match(dialogSource, /timeZone:\s*'Asia\/Manila'/);
    assert.match(dialogSource, /\+08:00/);
    assert.match(dialogSource, /expected_updated_at/);
    assert.match(dialogSource, /\/calendar\/events/);
});

test('delegation dialog supports scoped grant and revoke flows', () => {
    assert.match(authoritySource, /department_manager/);
    assert.match(authoritySource, /municipality_publisher/);
    assert.match(authoritySource, /\/calendar\/authorities/);
    assert.match(authoritySource, /Revoke/);
});

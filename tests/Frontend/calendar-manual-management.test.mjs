import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const indexSource = await readFile(new URL('../../resources/js/pages/Calendar/Index.tsx', import.meta.url), 'utf8');
const monthSource = await readFile(new URL('../../resources/js/components/calendar/CalendarMonthView.tsx', import.meta.url), 'utf8');
const dialogSource = await readFile(new URL('../../resources/js/components/calendar/CalendarManualEventDialog.tsx', import.meta.url), 'utf8');
const authoritySource = await readFile(new URL('../../resources/js/components/calendar/CalendarAuthorityDialog.tsx', import.meta.url), 'utf8');
const detailsSource = await readFile(new URL('../../resources/js/components/calendar/CalendarEventDetails.tsx', import.meta.url), 'utf8');
const adminSource = await readFile(new URL('../../resources/js/pages/Admin/Index.tsx', import.meta.url), 'utf8');

test('calendar workspace exposes independent municipality, office, and personal filters plus History and Archive tabs', () => {
    assert.match(indexSource, /key:\s*'municipality'/);
    assert.match(indexSource, /key:\s*'office'/);
    assert.match(indexSource, /key:\s*'personal'/);
    assert.match(indexSource, /navigateSection\('history'\)/);
    assert.match(indexSource, /navigateSection\('archive'\)/);
    assert.match(indexSource, /\/archive/);
    assert.match(indexSource, /\/restore/);
});

test('cancelled events are visually distinct across Month, Week, Day, and Schedule views', () => {
    assert.match(monthSource, /data-event-status=\{ev\.status\}/);
    assert.match(monthSource, /line-through/);
    assert.match(monthSource, /Cancelled/);
    assert.match(indexSource, /data-event-status=\{event\.status\}/);
    assert.match(indexSource, /line-through/);
});

test('calendar create, edit, cancel, archive, restore, and office delegation controls are server-gated', () => {
    assert.match(indexSource, /canCreateAny\s*=\s*permissions\.enabled/);
    assert.match(indexSource, /canDelegateOffice\s*=\s*permissions\.enabled/);
    assert.match(detailsSource, /event\?\.can_manage\s*&&\s*onEdit/);
    assert.match(detailsSource, /event\?\.can_manage\s*&&\s*onCancelEvent/);
    assert.match(detailsSource, /event\?\.can_archive\s*&&\s*onArchiveEvent/);
    assert.match(detailsSource, /event\?\.can_restore\s*&&\s*onRestoreEvent/);
    assert.match(detailsSource, /Confirm Cancellation/);
});

test('manual event dialog sends mandatory revision and renders actionable conflict reload state', () => {
    assert.match(dialogSource, /timeZone:\s*'Asia\/Manila'/);
    assert.match(dialogSource, /\+08:00/);
    assert.match(dialogSource, /payload\.revision\s*=/);
    assert.match(dialogSource, /data-conflict-banner="true"/);
    assert.match(dialogSource, /Reload Latest Event/);
});

test('calendar access dialog and admin panel support direct designation without mandatory external LGU authorization paperwork', () => {
    assert.match(authoritySource, /department_manager/);
    assert.match(authoritySource, /municipality_publisher/);
    assert.match(adminSource, /Calendar Management — Municipal Publishers/);
    assert.match(adminSource, /municipality_publisher/);
    assert.doesNotMatch(adminSource, /Documented LGU authorization reference/);
    assert.doesNotMatch(authoritySource, /Documented LGU authorization reference|Office Order|Executive Order/i);
});

test('cancel, archive, and restore actions surface actionable conflict banners and reload recovery', () => {
    assert.match(indexSource, /handleLifecycleError/);
    assert.match(indexSource, /onError:\s*handleLifecycleError/);
    assert.match(indexSource, /reloadLatestCalendar/);
    assert.match(indexSource, /data-conflict-banner="true"/);
    assert.match(detailsSource, /conflictError/);
    assert.match(detailsSource, /data-conflict-banner="true"/);
    assert.match(detailsSource, /Reload Latest Event/);
});

test('history and archive scope filters distinguish explicit empty selection and preserve filters across navigation', () => {
    assert.match(indexSource, /activeScopes\.length === 0 \? 'none'/);
    assert.match(indexSource, /scopes:\s*activeScopes\.length === 0 \? 'none'/);
    assert.match(indexSource, /navigateTo[\s\S]*buildQuery\(\{\s*view:\s*newView,\s*date:\s*newDate\s*\}\)/);
});

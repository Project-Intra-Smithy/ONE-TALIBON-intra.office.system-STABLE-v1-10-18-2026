import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { humanizeSlug } from '../../resources/js/lib/format.ts';

const showSource = await readFile(new URL('../../resources/js/pages/Transactions/Show.tsx', import.meta.url), 'utf8');
const createSource = await readFile(new URL('../../resources/js/pages/Transactions/Create.tsx', import.meta.url), 'utf8');
const indexSource = await readFile(new URL('../../resources/js/pages/Transactions/Index.tsx', import.meta.url), 'utf8');
const sectionsSource = await readFile(
    new URL('../../resources/js/components/transactions/DrrasWorkspaceSections.tsx', import.meta.url),
    'utf8',
);
const printViewSource = await readFile(
    new URL('../../resources/js/components/transactions/DrrasSlipPrintView.tsx', import.meta.url),
    'utf8',
);
const printCssSource = await readFile(new URL('../../resources/css/print.css', import.meta.url), 'utf8');
const reportsSource = await readFile(new URL('../../resources/js/pages/Reports/Index.tsx', import.meta.url), 'utf8');
const correspondenceActionSource = await readFile(
    new URL('../../resources/js/components/correspondence/CorrespondenceActionPanel.tsx', import.meta.url),
    'utf8',
);

test('Decision A: priority labels render as Routine, Urgent, and Immediate without mutating machine values', () => {
    assert.equal(humanizeSlug('normal'), 'Routine');
    assert.equal(humanizeSlug('high'), 'Urgent');
    assert.equal(humanizeSlug('urgent'), 'Immediate');
    assert.equal(humanizeSlug('recommend'), 'Recommended / Endorsed');
    assert.equal(humanizeSlug('no_deadline'), 'No Deadline');

    assert.match(createSource, /value:\s*'normal',\s*label:\s*'Routine'/);
    assert.match(createSource, /value:\s*'high',\s*label:\s*'Urgent'/);
    assert.match(createSource, /value:\s*'urgent',\s*label:\s*'Immediate'/);
    assert.match(indexSource, /filterOptions\.priorities\.map\(\(val\)\s*=>\s*\(\s*<option key=\{val\} value=\{val\}>\{humanizeSlug\(val\)\}<\/option>/);
    assert.match(correspondenceActionSource, /value="normal">Routine</);
    assert.match(correspondenceActionSource, /value="high">Urgent</);
    assert.match(correspondenceActionSource, /value="urgent">Immediate</);
    assert.match(reportsSource, /supports\('priority'\).*formatOption=\{humanizeSlug\}/);
});

test('Decision B & Package 2: Create form supports routing direction, progressive external sender fields, optional no-deadline opt-out, and multi-select purposes', () => {
    assert.match(createSource, /routing_direction/);
    assert.match(createSource, /source_document_no/);
    assert.match(createSource, /document_received_at/);
    assert.match(createSource, /external_sender_name/);
    assert.match(createSource, /external_sender_organization/);
    assert.match(createSource, /external_sender_contact/);
    assert.match(createSource, /physical_attachments_note/);
    assert.match(createSource, /No deadline specified \(Not indicated\)/);
    assert.match(createSource, /no_deadline/);
    assert.match(createSource, /routing_purposes/);
    assert.match(createSource, /routing_purpose_other/);
    assert.match(createSource, /Workflow authorization and executive approval remain governed by Action Required above/);
});

test('Packages 1, 3, and Decisions C/D/E: Interactive DRRAS workspace uses dynamic office identity, executed routing table, append-only review form, and non-PKI sign-off', () => {
    assert.match(sectionsSource, /data-drras-identification="true"/);
    assert.match(sectionsSource, /data-drras-routing-table="true"/);
    assert.match(sectionsSource, /data-drras-technical-review="true"/);
    assert.match(sectionsSource, /data-drras-disposition="true"/);
    assert.match(sectionsSource, /talibonAssets\.municipalSeal/);
    assert.match(sectionsSource, /resolveOfficeLogo/);
    assert.match(sectionsSource, /header\.republic/);
    assert.match(sectionsSource, /header\.province/);
    assert.match(sectionsSource, /header\.municipality/);
    assert.doesNotMatch(sectionsSource, /MUNICIPAL PLANNING, ZONING AND COORDINATION OFFICE/);
    assert.match(sectionsSource, /Date \/ Time Received/);
    assert.match(sectionsSource, /Date \/ Time Released/);
    assert.match(sectionsSource, /Findings \/ Observations/);
    assert.match(sectionsSource, /Recommendations \/ Required Next Action/);
    assert.match(sectionsSource, /\/transactions\/\$\{transactionId\}\/review-entries/);
    assert.match(sectionsSource, /Prepared \/ Reviewed By/);
    assert.match(sectionsSource, /Recommended By/);
    assert.match(sectionsSource, /Action \/ Approval/);
    assert.match(sectionsSource, /disposition\.electronicAttributionNotice/);
});

test('Package 4: Print DRRAS view reproduces the institutional 6-section slip and hides screen chrome cleanly', () => {
    assert.match(showSource, /DrrasSlipPrintView/);
    assert.match(showSource, /Print DRRAS \/ Save PDF/);
    assert.match(showSource, /window\.print\(\)/);
    assert.match(showSource, /drras-screen-only/);
    assert.match(showSource, /transition\('recommend'\)/);

    assert.match(printViewSource, /Printable Document Routing, Review and Action Slip/);
    assert.match(printViewSource, /drras-print-surface/);
    assert.match(printViewSource, /header\.documentTitle/);
    assert.match(printViewSource, /ACTION REQUIRED \/ PURPOSE OF ROUTING/);
    assert.match(printViewSource, /ROUTING AND ACTION INFORMATION/);
    assert.match(printViewSource, /TECHNICAL REVIEW/);
    assert.match(printViewSource, /FINDINGS \/ OBSERVATIONS/);
    assert.match(printViewSource, /RECOMMENDATIONS \/ REQUIRED NEXT ACTION/);
    assert.match(printViewSource, /PREPARED \/ REVIEWED BY/);
    assert.match(printViewSource, /RECOMMENDED BY/);
    assert.match(printViewSource, /ACTION \/ APPROVAL/);
    assert.doesNotMatch(printViewSource, /MUNICIPAL PLANNING, ZONING AND COORDINATION OFFICE/);

    assert.match(printCssSource, /body:has\(\.drras-print-surface\) #portal-content::before/);
    assert.match(printCssSource, /\.drras-screen-only/);
    assert.match(printCssSource, /\.drras-print-signoff/);
    assert.match(printCssSource, /break-inside:\s*avoid/);
    assert.match(printCssSource, /word-break:\s*normal/);
    assert.match(sectionsSource, /dateReceivedHasTime === false/);
    assert.match(sectionsSource, /receivedAtHasTime === false/);
    assert.match(printViewSource, /receivedAtHasTime === false/);
});

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const dir = path.dirname(fileURLToPath(import.meta.url));
const read = (relativePath) => fs.readFileSync(path.join(dir, relativePath), 'utf8');

test('Transactions/Create enforces same-department colleague selection and non-self assignment guidance', () => {
    const createPage = read('../../resources/js/pages/Transactions/Create.tsx');

    assert.match(createPage, /actorDepartmentId\?: number \| null/);
    assert.match(createPage, /intraOfficeDirectEnabled\?: boolean/);
    assert.match(createPage, /data-request-mode="intra_office_direct"/);
    assert.match(createPage, /Same-department colleague request:/);
    assert.match(createPage, /required=\{isSameOfficeRequest\}/);
    assert.match(createPage, /Select eligible colleague/);
});

test('Transactions/Show renders assignment-bound acknowledge action, concurrency sequence, bounded intra-office controls, and pending alternate validator notice', () => {
    const showPage = read('../../resources/js/pages/Transactions/Show.tsx');
    const formatLib = read('../../resources/js/lib/format.ts');

    assert.match(showPage, /expected_assignment_sequence: tx\.assignment_sequence \?\? 0/);
    assert.match(showPage, /canAcknowledge && liveState !== 'expired'/);
    assert.match(showPage, /Acknowledge Assignment/);
    assert.match(showPage, /transition\('acknowledge'\)/);
    assert.match(showPage, /data-validation-state="pending-alternate-validator"/);
    assert.match(showPage, /Awaiting independent validation/);
    assert.match(showPage, /Same-Office Request/);
    assert.match(showPage, /canReturnOrigin && \(/);
    assert.match(showPage, /canForward && \(/);
    assert.match(formatLib, /acknowledge:\s*'Assignment Acknowledged'/);
    assert.match(formatLib, /intra_office_direct:\s*'Same-Office Request'/);
});

test('Transactions/Index integrates department-head Validation Alternates dialog and same-office row badge', () => {
    const indexPage = read('../../resources/js/pages/Transactions/Index.tsx');
    const dialog = read('../../resources/js/components/work-queue/ValidationDelegatesDialog.tsx');

    assert.match(indexPage, /validationDelegates\?: ValidationDelegatesWorkspace \| null/);
    assert.match(indexPage, /Validation Alternates/);
    assert.match(indexPage, /<ValidationDelegatesDialog/);
    assert.match(indexPage, /item\.requestMode === 'intra_office_direct'/);
    assert.match(dialog, /\/work-requests\/validation-delegates/);
    assert.match(dialog, /Alternate Work Request Validators/);
    assert.match(dialog, /cannot self-approve their own submitted output/);
});

import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import {
    buildManagedQueryParams,
    formatByteSize,
} from '../../resources/js/components/documents/managedFilesTypes.ts';

const indexSource = await readFile(new URL('../../resources/js/pages/Documents/Index.tsx', import.meta.url), 'utf8');
const workspaceSource = await readFile(new URL('../../resources/js/components/documents/ManagedFilesWorkspace.tsx', import.meta.url), 'utf8');

test('Document Center preserves Records Register and Attached Files alongside Managed Files mode', () => {
    assert.match(indexSource, /href="\/documents\?mode=records"/);
    assert.match(indexSource, /Records Register/);
    assert.match(indexSource, /href="\/documents\?mode=files"/);
    assert.match(indexSource, /Attached Files/);
    assert.match(indexSource, /href="\/documents\?mode=managed"/);
    assert.match(indexSource, /Managed Files/);
    assert.match(indexSource, /<ManagedFilesWorkspace\s+managed=\{managed\}\s*\/>/);
});

test('Managed Files workspace provides breadcrumbs, list/grid toggle, immutable versions, archive/restore, and read-only banner', () => {
    assert.match(workspaceSource, /aria-label="Folder breadcrumb"/);
    assert.match(workspaceSource, /aria-label="List view"/);
    assert.match(workspaceSource, /aria-label="Grid view"/);
    assert.match(workspaceSource, /Immutable Versions/);
    assert.match(workspaceSource, /Upload New Immutable Version/);
    assert.match(workspaceSource, /Archive Document/);
    assert.match(workspaceSource, /Restore Document/);
    assert.match(workspaceSource, /Institutional DMS is currently in read-only mode/);
    assert.match(workspaceSource, /does not alter access authority/);
});

test('Managed Files workspace provides shared-drive navigation, preview, edit, progressive-disclosure upload, and direct manager designation without LGU paperwork', () => {
    assert.match(workspaceSource, /My Office/);
    assert.match(workspaceSource, /Municipal Files/);
    assert.match(workspaceSource, /Document Type \(Optional\)/);
    assert.match(workspaceSource, /Functional Classification \(Optional\)/);
    assert.match(workspaceSource, /Confidentiality/);
    assert.match(workspaceSource, /External Reference \(Optional\)/);
    assert.match(workspaceSource, /Open Preview/);
    assert.match(workspaceSource, /Edit Details/);
    assert.match(workspaceSource, /describeEffectiveAudience/);
    assert.match(workspaceSource, /data-upload-effective-audience="true"/);
    assert.match(workspaceSource, /data-edit-effective-audience="true"/);
    assert.match(workspaceSource, /data-document-effective-audience="true"/);
    assert.doesNotMatch(workspaceSource, /LGU Authorization Reference \(Required\)/);
});

test('managedFilesTypes helpers format bytes and construct bounded query parameters', () => {
    assert.equal(formatByteSize(0), '0 B');
    assert.equal(formatByteSize(512), '512 B');
    assert.equal(formatByteSize(2048), '2.0 KB');
    assert.equal(formatByteSize(2 * 1024 * 1024), '2.00 MB');

    const params = buildManagedQueryParams({
        collection: '11111111-1111-1111-1111-111111111111',
        folder: '22222222-2222-2222-2222-222222222222',
        managed_search: 'CLUP',
        managed_view: 'grid',
        managed_confidentiality: 'internal',
        managed_document_type: 'PLN',
        managed_classification: 'PLN',
        include_archived: true,
    });

    assert.deepEqual(params, {
        mode: 'managed',
        collection: '11111111-1111-1111-1111-111111111111',
        folder: '22222222-2222-2222-2222-222222222222',
        managed_search: 'CLUP',
        managed_view: 'grid',
        managed_confidentiality: 'internal',
        managed_document_type: 'PLN',
        managed_classification: 'PLN',
        include_archived: '1',
    });
});

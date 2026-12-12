import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import test from 'node:test';

const require = createRequire(import.meta.url);
const ts = require('typescript');

const source = readFileSync(new URL('../../resources/js/pages/Departments/Index.tsx', import.meta.url), 'utf8');
const transpiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, target: ts.ScriptTarget.ES2020 },
    reportDiagnostics: true,
});

assert.equal(
    (transpiled.diagnostics ?? []).filter((d) => d.category === ts.DiagnosticCategory.Error).length,
    0,
);

const stub = () => null;
const mod = { exports: {} };
const requireStub = (name) => {
    if (name === 'react') return { useId: () => 'id', useState: () => ['', stub] };
    if (name === 'lucide-react') return new Proxy({}, { get: () => stub });
    if (name === 'react/jsx-runtime') return { jsx: stub, jsxs: stub };
    if (name.includes('components/ui')) return { EmptyState: stub, KpiCard: stub, PageHeader: stub };
    if (name.includes('lib/format')) return { humanizeSlug: (value) => String(value) };
    if (name.includes('AppLayout') || name.includes('OfficeLogo')) return { __esModule: true, default: stub };
    throw new Error(`Unexpected import: ${name}`);
};

new Function('require', 'module', 'exports', transpiled.outputText)(requireStub, mod, mod.exports);

const { directoryRecordsUnavailableLabel, safeRecordsHref } = mod.exports;

const baseEntry = {
    key: 'FOCAL-001',
    group: 'Planning',
    shortName: 'MPDO',
    name: 'Municipal Planning and Development Office',
    responsibility: 'Comprehensive development planning',
    backingDepartmentCode: null,
    recordsHref: null,
    routable: false,
};

test('enrolled and routable offices are not labeled as office enrollment pending and do not gain records links', () => {
    const entry = { ...baseEntry, backingDepartmentCode: 'MPDO', routable: true, recordsHref: null };
    const label = directoryRecordsUnavailableLabel(entry);

    assert.equal(label, 'Office enrolled and routable · Records access unavailable — authority pending');
    assert.doesNotMatch(label, /office enrollment pending/i);
    assert.equal(safeRecordsHref(entry), null);
});

test('enrolled but non-routable offices distinguish routing inactivity from pending enrollment', () => {
    const entry = { ...baseEntry, backingDepartmentCode: 'ENG', routable: false, recordsHref: null };
    const label = directoryRecordsUnavailableLabel(entry);

    assert.equal(label, 'Office enrolled (routing inactive) · Records access unavailable — authority pending');
    assert.doesNotMatch(label, /office enrollment pending/i);
    assert.equal(safeRecordsHref(entry), null);
});

test('unenrolled reference offices retain office enrollment pending copy', () => {
    const label = directoryRecordsUnavailableLabel(baseEntry);

    assert.equal(label, 'Records access unavailable — authority pending — office enrollment pending');
    assert.equal(safeRecordsHref(baseEntry), null);
});

import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import test from 'node:test';

const read = (path) => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');

test('PL-07: Plans, PPAs, and Planning Maps connect exclusively to server-authorized Laravel endpoints with zero localStorage persistence or synthetic blob downloads', () => {
    const plansPage = read('resources/js/pages/Plans/Index.tsx');
    const ppasPage = read('resources/js/pages/PPAs/Index.tsx');
    const mapsPage = read('resources/js/pages/PlanningMaps/Index.tsx');
    const docsPanel = read('resources/js/components/planning/SupportingDocsPanel.tsx');
    const staffModal = read('resources/js/components/planning/DesignatedStaffModal.tsx');

    for (const [name, source] of [
        ['Plans/Index.tsx', plansPage],
        ['PPAs/Index.tsx', ppasPage],
        ['PlanningMaps/Index.tsx', mapsPage],
        ['SupportingDocsPanel.tsx', docsPanel],
        ['DesignatedStaffModal.tsx', staffModal],
    ]) {
        assert.doesNotMatch(source, /localStorage\.|sessionStorage\.|planningStore|URL\.createObjectURL/, `${name} must not use client-side storage or synthetic blob downloads`);
    }

    assert.match(plansPage, /router\.post\(\s*'\/development-plans'/);
    assert.match(ppasPage, /router\.post\(\s*'\/ppas'/);
    assert.match(ppasPage, /\/ppas\/export\/csv/);
    assert.match(mapsPage, /router\.post\(\s*'\/planning-maps'/);
    assert.match(docsPanel, /router\.post\('\/planning\/attachments'/);
    assert.match(staffModal, /router\.post\(\s*'\/planning\/designated-staff'/);
});

test('PL-08: PlanningMaps removes fabricated SVG schematics, uses real local OSM basemap layers and verified open-licensed plates with zero third-party tile leakage', () => {
    const mapsPage = read('resources/js/pages/PlanningMaps/Index.tsx');
    const referenceMap = read('resources/js/components/maps/InteractiveReferenceMap.tsx');
    const refCatalog = read('resources/js/data/talibonReferenceCatalog.ts');
    assert.match(mapsPage, /awaiting_official_gis/);
    assert.doesNotMatch(mapsPage, /SCHEMATIC PLATE · NOT AN OFFICIAL CADASTRAL SURVEY|<ellipse\b|viewBox="0 0 640 260"/);
    assert.match(mapsPage, /No cartographic plate attached to this record yet\./);
    assert.match(mapsPage, /Road Network \(OSM\)/);
    assert.doesNotMatch(mapsPage, /tile\.openstreetmap\.org|cartocdn\.com|mapbox\.com|googleapis\.com/);
    assert.doesNotMatch(referenceMap, /tile\.openstreetmap\.org|cartocdn\.com|mapbox\.com|googleapis\.com/);
    assert.doesNotMatch(refCatalog, /localStorage\.|sessionStorage\.|planningStore|talibon-clup-zoning\.jpg|talibon-hazard-drrm\.jpg|talibon-ppdo-base\.jpg/);
    assert.match(refCatalog, /\/maps\/talibon-barangay-base\.jpg/);
    assert.match(refCatalog, /\/maps\/talibon-islands\.jpg/);
    assert.match(refCatalog, /https:\/\/creativecommons\.org\/licenses\/by-sa\/4\.0/);
    assert.match(referenceMap, /\/maps\/talibon-basemap\.geojson/);
    assert.match(referenceMap, /https:\/\/www\.openstreetmap\.org\/copyright/);
    assert.match(referenceMap, /https:\/\/opendatacommons\.org\/licenses\/odbl\/1-0\//);
    assert.match(referenceMap, /OpenStreetMap contributors/);

    const basemap = JSON.parse(read('public/maps/talibon-basemap.geojson'));
    assert.equal(basemap.type, 'FeatureCollection');
    assert.match(basemap.metadata?.source ?? '', /https:\/\/www\.openstreetmap\.org\/copyright/);
    assert.match(basemap.metadata?.license ?? '', /https:\/\/opendatacommons\.org\/licenses\/odbl\/1-0\//);
    assert.match(basemap.metadata?.disclaimer ?? '', /indicative/i);
    assert.equal(basemap.features.filter((f) => f.properties?.layer === 'talibon_boundary').length, 1);
    assert.ok(basemap.features.some((f) => f.properties?.layer === 'road'));
    assert.ok(basemap.features.some((f) => f.properties?.layer === 'river'));
    assert.ok(basemap.features.some((f) => f.properties?.layer === 'place_label'));
    const labelNames = basemap.features
        .filter((f) => ['municipal_hall', 'talibon_barangay', 'place_label'].includes(f.properties?.layer))
        .map((f) => (f.properties?.name ?? '').trim().toLowerCase());
    assert.equal(new Set(labelNames).size, labelNames.length, 'Basemap labels must not contain duplicates');
    assert.equal(existsSync(new URL('../../public/maps/ppdo-bohol-talibon-base-map.jpg', import.meta.url)), false);
    assert.equal(existsSync(new URL('../../public/maps/talibon-ppdo-base.jpg', import.meta.url)), false);
    assert.equal(existsSync(new URL('../../public/maps/talibon-clup-zoning.jpg', import.meta.url)), false);
    assert.equal(existsSync(new URL('../../public/maps/talibon-hazard-drrm.jpg', import.meta.url)), false);
});

test('HELD boundaries: Messages and unverified Correspondence mutations remain fail-closed in routes/web.php', () => {
    const routes = read('routes/web.php');
    assert.match(routes, /Route::get\('\/messages'.*DenyUnapprovedMessaging::class/);
    assert.match(routes, /Route::post\('\/messages\/feed'[\s\S]*?DenyUnapprovedMessaging::class/);
    assert.match(routes, /Route::post\('\/correspondence\/\{correspondence\}\/workspace\/register'.*DenyUnverifiedCorrespondenceMutations::class/);
    assert.match(routes, /Route::get\('\/hris', fn \(\) => redirect\(\)->route\('employees\.index'\)\)/);
});

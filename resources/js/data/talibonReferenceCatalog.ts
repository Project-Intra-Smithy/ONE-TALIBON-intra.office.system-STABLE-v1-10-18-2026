export const TALIBON_BARANGAYS = [
    'Bagacay',
    'Balintawak',
    'Burgos',
    'Busalian',
    'Calituban',
    'Cataban',
    'Guindacpan',
    'Magsaysay',
    'Mahanay',
    'Nocnocan',
    'Poblacion',
    'Rizal',
    'Sag',
    'San Agustin',
    'San Carlos',
    'San Francisco',
    'San Isidro',
    'San Jose',
    'San Pedro',
    'San Roque',
    'Santo Niño',
    'Sikatuna',
    'Suba',
    'Tanghaligue',
    'Zamora',
] as const;

export type PublicReferencePlate = {
    code: string;
    title: string;
    category: string;
    color: string;
    description: string;
    imageUrl?: string;
    filename?: string;
    sourceLabel: string;
    sourceUrl: string;
    licenseLabel: string;
    licenseUrl: string;
    coverage: string;
    barangays: readonly string[];
    scale: string;
    crs: string;
    lat: number;
    lng: number;
    legendNotes: string;
};

/**
 * Read-only indicative public geographic reference plates with substantiated
 * open licenses (CC BY-SA 4.0 / ODbL 1.0) or external official source links.
 * Distinct from server-persisted Municipal Planning Map Records; never uses
 * fabricated zoning/hazard overlays or client-side storage.
 */
export const PUBLIC_REFERENCE_PLATES: readonly PublicReferencePlate[] = [
    {
        code: 'REF-TAL-BRGY',
        title: 'Talibon 25-Barangay Political & Administrative Reference',
        category: 'Macro & Spatial',
        color: '#0e4d36',
        description:
            'Color-coded indicative administrative reference showing Talibon mainland and Danajon Bank island barangay jurisdictions from Burgos–Magsaysay to San Agustin–San Roque and offshore islands.',
        imageUrl: '/maps/talibon-barangay-base.jpg',
        filename: 'talibon-25-barangay-reference.jpg',
        sourceLabel: 'BhlJRama via Wikimedia Commons (File:Map_of_Talibon.png, 2015-03-07; resized/converted to 1200×1151 JPEG)',
        sourceUrl: 'https://commons.wikimedia.org/wiki/File:Map_of_Talibon.png',
        licenseLabel: 'CC BY-SA 4.0',
        licenseUrl: 'https://creativecommons.org/licenses/by-sa/4.0',
        coverage: 'Indicative mainland & island barangay labels shown in source image',
        barangays: TALIBON_BARANGAYS,
        scale: 'Not specified in source',
        crs: 'Not specified in source',
        lat: 10.1355,
        lng: 124.306,
        legendNotes:
            'Adapted (resized/converted to JPEG) from Wikimedia Commons File:Map_of_Talibon.png under CC BY-SA 4.0. Indicative only; not an official cadastral survey.',
    },
    {
        code: 'REF-TAL-ISLANDS',
        title: 'Talibon Offshore Islands, Coastal & Hydrology Reference',
        category: 'Environment & Coastal',
        color: '#0f766e',
        description:
            'Monochrome hydrology and offshore island reference highlighting Mahanay, Busalian, Suba, Calituban, Guindacpan, Sag, Cataban, and Nocnocan along the Danajon Bank corridor and inland drainage creeks.',
        imageUrl: '/maps/talibon-islands.jpg',
        filename: 'talibon-islands-hydrology-reference.jpg',
        sourceLabel: 'Alice Zhang Mengping via Wikimedia Commons (File:Talibon_bw-001.jpg, 2017-02-04 / uploaded 2017-02-11; downscaled to 1200×1229 JPEG)',
        sourceUrl: 'https://commons.wikimedia.org/wiki/File:Talibon_bw-001.jpg',
        licenseLabel: 'CC BY-SA 4.0',
        licenseUrl: 'https://creativecommons.org/licenses/by-sa/4.0',
        coverage: 'Indicative offshore islands & mainland waterways shown in source image',
        barangays: ['Mahanay', 'Busalian', 'Suba', 'Calituban', 'Guindacpan', 'Sag', 'Cataban', 'Nocnocan'],
        scale: 'Not specified in source',
        crs: 'Not specified in source',
        lat: 10.228,
        lng: 124.318,
        legendNotes:
            'Adapted (downscaled JPEG) from Wikimedia Commons File:Talibon_bw-001.jpg under CC BY-SA 4.0. Indicative only; not an official cadastral survey.',
    },
    {
        code: 'REF-TAL-OSM-ROADS',
        title: 'Talibon Road Network & Municipal Center Vector Basemap',
        category: 'Infrastructure & Utilities',
        color: '#b45309',
        description:
            'Locally served OpenStreetMap vector basemap (/maps/talibon-basemap.geojson) displaying Talibon coastline, offshore islands, classified road corridors, rivers, and municipal center coordinates.',
        sourceLabel: 'OpenStreetMap contributors (Overpass API extract)',
        sourceUrl: 'https://www.openstreetmap.org/copyright',
        licenseLabel: 'ODbL 1.0',
        licenseUrl: 'https://opendatacommons.org/licenses/odbl/1-0/',
        coverage: 'Talibon Mainland, Road Corridors & Adjacent Northern Bohol',
        barangays: ['Poblacion', 'Bagacay', 'Tanghaligue', 'Santo Niño', 'San Jose', 'Balintawak', 'San Agustin', 'San Roque'],
        scale: 'Interactive Vector (Zoom 10–16)',
        crs: 'EPSG:4326 (WGS 84)',
        lat: 10.1508,
        lng: 124.3268,
        legendNotes:
            'Rendered directly in the interactive Leaflet map below. Rust-orange: National/Primary roads · Amber: Provincial roads · Blue: Rivers & creeks · Emerald: Indicative municipal boundary.',
    },
    {
        code: 'REF-TAL-PPDO-EXT',
        title: 'PPDO Bohol Official Talibon Base & CLUP Reference (External)',
        category: 'Macro & Spatial',
        color: '#1d4ed8',
        description:
            'Official PPDO Bohol Talibon Basic Maps portal. Bundled redistribution is withheld pending explicit redistribution permission; official CLUP zoning plates await MPDO upload.',
        sourceLabel: 'Provincial Planning and Development Office (PPDO) Bohol',
        sourceUrl: 'https://ppdo.bohol.gov.ph/maps/municipal-maps/2nd-district/talibon/basic-maps/',
        licenseLabel: 'External Official Reference (Not Redistributed)',
        licenseUrl: 'https://ppdo.bohol.gov.ph/maps/municipal-maps/2nd-district/talibon/basic-maps/',
        coverage: 'Municipality of Talibon (External Portal)',
        barangays: ['Poblacion', 'San Jose', 'San Isidro', 'San Pedro', 'San Francisco'],
        scale: '1 : 100,000 (External Sheet)',
        crs: 'WGS 84 / UTM Zone 51N',
        lat: 10.1465,
        lng: 124.3115,
        legendNotes:
            'Use the official external PPDO Bohol link for provincial base sheets; official municipal CLUP zoning plates must be uploaded through the protected MPDO attachment workflow.',
    },
    {
        code: 'REF-TAL-DRRM-EXT',
        title: 'PPDO Bohol Talibon Hazard Maps Reference (External)',
        category: 'Hazard & DRRM',
        color: '#b91c1c',
        description:
            'Official PPDO Bohol Talibon Hazard Maps portal (landslide, storm surge, liquefaction, tsunami reference sheets). No synthetic hazard overlays are fabricated inside this portal.',
        sourceLabel: 'Provincial Planning and Development Office (PPDO) Bohol',
        sourceUrl: 'https://ppdo.bohol.gov.ph/maps/municipal-maps/2nd-district/talibon/hazard-maps/',
        licenseLabel: 'External Official Reference (Not Redistributed)',
        licenseUrl: 'https://ppdo.bohol.gov.ph/maps/municipal-maps/2nd-district/talibon/hazard-maps/',
        coverage: 'Talibon Coastal & Upland Hazard Sectors (External Portal)',
        barangays: ['Poblacion', 'San Francisco', 'San Pedro', 'Rizal', 'Magsaysay', 'Sikatuna', 'Zamora'],
        scale: 'External Hazard Reference Sheets',
        crs: 'WGS 84 / UTM Zone 51N',
        lat: 10.1185,
        lng: 124.289,
        legendNotes:
            'Official MGB / PHIVOLCS / MDRRMO hazard layers must be uploaded by MPDO as verified private cartographic plates.',
    },
] as const;

# Talibon Planning Maps — Local Basemap & Reference Plate Provenance

**Mission:** `OT-PLANNING-MAPS-FIX-R1` (Parity Restoration Follow-up)  
**Serving Mode:** 100% locally served open-licensed static assets under `public/maps/` — zero third-party tile servers, zero paid services, zero external runtime dependencies.

## 1. Active Locally Served Repository Assets (Verified Open Licenses)

| Repository Path | Size | SHA-256 | Upstream Source & Author | License |
|---|---:|---|---|---|
| `public/maps/talibon-basemap.geojson` | 404,927 B | `81d95350f4ae96226a317804d6bf4279fb9187b795fee63ab47a77a0aaab518b` | OpenStreetMap contributors via Overpass API (`https://www.openstreetmap.org/copyright`, raw SHA-256 `2be5a3e2d921755eb23a1d809bc312bee04348794fccaf91eaa01d86919e0c3e`, deduplicated labels) | **ODbL 1.0** (`https://opendatacommons.org/licenses/odbl/1-0/`) |
| `public/maps/talibon-barangay-base.jpg` | 84,382 B | `ca1f81d19bfcdd1815827e208fa00d1900b72940cedd24b735cdca45e00a39b7` | `BhlJRama` via Wikimedia Commons (`https://commons.wikimedia.org/wiki/File:Map_of_Talibon.png`, uploaded `2015-03-07`, original `2586×2480` PNG; adapted by resizing/converting to `1200×1151` JPEG) | **CC BY-SA 4.0** (`https://creativecommons.org/licenses/by-sa/4.0`) |
| `public/maps/talibon-islands.jpg` | 171,798 B | `6d82f3f42e42929aa031c533f4503030252a785dff3ecade7e00e163666fe07a` | `Alice Zhang Mengping` via Wikimedia Commons (`https://commons.wikimedia.org/wiki/File:Talibon_bw-001.jpg`, created `2017-02-04` / uploaded `2017-02-11`, original `7520×7700` JPEG; adapted by downscaling to `1200×1229` JPEG) | **CC BY-SA 4.0** (`https://creativecommons.org/licenses/by-sa/4.0`) |

## 2. Removed Inherited Donor JPEGs (Deleted from Deployable `public/maps/`)

Direct visual, repo-wide reference, and upstream inspection of the remaining 3 historical donor JPEGs confirmed zero live application references and unsubstantiated/fabricated status; all 3 have been **deleted from `public/maps/`** so they are never publicly served in deployable packages:

| Removed Path | Size | SHA-256 | Finding & Disposition |
|---|---:|---|---|
| `public/maps/talibon-ppdo-base.jpg` | 195,063 B | `cb7fd96779e4b865c6b639e3a8c1662e368c555ba06525ce0d07a3558a458681` | PPDO Bohol `Base Map A4 Landscape.jpg`. No explicit redistribution license published on `ppdo.bohol.gov.ph`. **Removed from `public/maps/`**; linked externally to `https://ppdo.bohol.gov.ph/maps/municipal-maps/2nd-district/talibon/basic-maps/`. |
| `public/maps/talibon-clup-zoning.jpg` | 177,085 B | `4a621bab78bef305835ece1077c2e3b80fc90312fe1e6595169933140bdab29a` | Fabricated mockup: PPDO Bohol base map with 4 translucent synthetic ovals and a fake legend box overlaid. **Removed from `public/maps/`** (no fabricated zoning geometry). |
| `public/maps/talibon-hazard-drrm.jpg` | 177,864 B | `0cb04366ade1d72c043d5d4fa7611f26be65a3585fe10d47495c6f6987e34470` | Fabricated mockup: PPDO Bohol base map with 3 translucent synthetic ovals and a fake legend box overlaid. **Removed from `public/maps/`**; linked externally to `https://ppdo.bohol.gov.ph/maps/municipal-maps/2nd-district/talibon/hazard-maps/`. |

## 3. Compliance, Attribution & Indicative Disclaimers

- **OpenStreetMap (ODbL 1.0):** Rendered in Leaflet attribution with clickable links to `https://www.openstreetmap.org/copyright` and `https://opendatacommons.org/licenses/odbl/1-0/`, and embedded in `public/maps/talibon-basemap.geojson` metadata.
- **Wikimedia Commons (CC BY-SA 4.0):** Rendered in `MapPlateDialog` metadata with clickable author/source links (`File:Map_of_Talibon.png`, `File:Talibon_bw-001.jpg`) and `https://creativecommons.org/licenses/by-sa/4.0`.
- **Separation from Official Municipal Records:** Read-only public reference plates are clearly separated from server-persisted Municipal Planning Map Records (`awaiting_official_gis`). Official Talibon CLUP zoning and MGB/PHIVOLCS hazard plates remain an external MPDO upload requirement through the existing protected attachment workflow.

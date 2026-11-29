# Talibon Planning Maps — Local Basemap Provenance & Licensing

**Mission:** `OT-PLANNING-MAPS-FIX-R1`  
**Acquisition Date:** 2026-11-29 (PHT)  
**Serving Mode:** 100% locally served static GeoJSON under `public/maps/` — zero third-party tile servers, zero paid services, zero external runtime dependencies.

## 1. Locally Served Repository Asset

| Repository Path | Size | SHA-256 | License |
|---|---:|---|---|
| `public/maps/talibon-basemap.geojson` | 406,319 B | `6c389b8192b149f831293dd56416e7e934be5eb51a55a4c2310f27167e9f6118` | **Open Database License (ODbL) v1.0** (`https://opendatacommons.org/licenses/odbl/1-0/`) |

## 2. Upstream Open Data Source & Integrity

- **Source:** OpenStreetMap contributors (`https://www.openstreetmap.org/copyright`)
- **Retrieval Endpoint:** `https://overpass-api.de/api/interpreter`
- **Raw Overpass Response Size / SHA-256:** `4,401,062 B` / `2be5a3e2d921755eb23a1d809bc312bee04348794fccaf91eaa01d86919e0c3e` (`41,635` elements)
- **CRS:** `EPSG:4326` (WGS 84)
- **Geographic Extent:** Talibon, Bohol & immediate northern Bohol / Danajon Bank context (`124.12°E–124.50°E, 9.97°N–10.29°N`)
- **Included Derived Layers (`talibon-basemap.geojson`):**
  - `neighbor_land` (`1` MultiPolygon): Bohol mainland (`relation/3625899`) + `30` closed coastline islands/islets clipped to extent.
  - `talibon_boundary` (`1` MultiPolygon): Indicative Talibon municipal boundary (`relation/16123774`, `admin_level=6`).
  - `talibon_barangay` (`10` MultiPolygons): OSM-mapped Talibon barangay/island administrative polygons (`admin_level=10`).
  - `reef` (`11` LineStrings): Danajon Bank reefs/shoals (`natural=reef|shoal`).
  - `river` (`105` LineStrings): Rivers & streams (`waterway=river|stream`) within Talibon.
  - `road` (`1,161` LineStrings): National (`trunk`/`primary`), Provincial (`secondary`/`tertiary`), Municipal (`unclassified`), and Barangay (`residential`) road networks.
  - `municipal_hall` (`6` Points) & `place_label` (`45` Points): Talibon municipal center (`10.15082°N, 124.32678°E`), adjacent municipal centers, and Talibon barangay/village/island place labels.

## 3. License & Redistribution Compliance (ODbL 1.0)

- **Permitted Redistribution:** OpenStreetMap data is explicitly licensed under the **Open Database License (ODbL) v1.0** (`https://www.openstreetmap.org/copyright`), which expressly permits copying, distributing, transmitting, adapting, and bundling derived static geographic extracts in web applications without prior individual permission, subject to attribution and ODbL notice.
- **Required Attribution (Rendered in Leaflet UI & GeoJSON Metadata):** `© OpenStreetMap contributors (ODbL 1.0) · Indicative`.
- **Share-Alike / Derivative Database Notice:** `public/maps/talibon-basemap.geojson` is a direct filtered/simplified extract of OpenStreetMap data with no proprietary municipal data mixed in; it remains available under ODbL 1.0.
- **Indicative-Boundary Disclaimer:** All boundaries, coastlines, hydrography, and road networks in `talibon-basemap.geojson` are indicative geographic references only — they are **not** official cadastral surveys or legally binding zoning clearances and remain subject to official MPDO/DHSUD/NAMRIA verification.

## 4. Removed Unresolved Assets & Remaining External MPDO Requirement

- **Removed GADM / PPDO-Bohol Bundled Assets:** Earlier draft assets derived from PPDO-Bohol `Boundaries.7z` (which depends on GADM, whose license at `https://gadm.org/license.html` restricts redistribution without prior written permission) and `Base Map A4 Landscape.jpg` (lacking explicit redistribution license terms) were removed from this deployable candidate and replaced exclusively with ODbL 1.0 OpenStreetMap reference geometry.
- **Official MPDO Plates Still Awaiting Upload:** Public open datasets do not provide Talibon's legally adopted CLUP zoning ordinance plates or certified cadastral GIS layers. Thematic records remain honestly marked `awaiting_official_gis` until MPDO uploads official plates through the existing protected attachment workflow.

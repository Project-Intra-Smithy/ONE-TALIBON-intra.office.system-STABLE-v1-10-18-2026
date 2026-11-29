import { groupMapPins } from './groupMapPins';
import L from 'leaflet';
import { Dialog } from '../ui/Dialog';
import { LocateFixed, Minus, Plus } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import 'leaflet/dist/leaflet.css';

const TALIBON_CENTER = { lat: 10.151, lng: 124.327 };
const TALIBON_BOUNDS: L.LatLngBoundsExpression = [
    [9.93, 124.08],
    [10.33, 124.53],
];
const DEFAULT_BASEMAP_URL = '/maps/talibon-basemap.geojson';

type BasemapFeature = GeoJSON.Feature<GeoJSON.Geometry, {
    layer?: string;
    name?: string;
    road_class?: string;
    is_talibon?: boolean;
    label_pt?: [number, number];
}>;

type BasemapCollection = GeoJSON.FeatureCollection<GeoJSON.Geometry, NonNullable<BasemapFeature['properties']>>;

const basemapCache = new Map<string, Promise<BasemapCollection>>();

function loadBasemap(url: string): Promise<BasemapCollection> {
    const existing = basemapCache.get(url);
    if (existing) return existing;
    const req = fetch(url, { credentials: 'same-origin' })
        .then((res) => {
            if (!res.ok) throw new Error(`Basemap HTTP ${res.status}`);
            return res.json() as Promise<BasemapCollection>;
        })
        .catch((err) => {
            basemapCache.delete(url);
            throw err;
        });
    basemapCache.set(url, req);
    return req;
}

function getBasemapPalette(night: boolean) {
    return night
        ? {
            neighborFill: '#1b2b3b',
            neighborStroke: '#334a60',
            barangayFill: '#1f3644',
            barangayStroke: '#3a5c72',
            municipalStroke: '#34d399',
            reefStroke: '#2dd4bf',
            riverStroke: '#38bdf8',
            nationalRoad: '#f59e0b',
            provincialRoad: '#d97706',
            localRoad: '#64748b',
            labelColor: '#cbd5e1',
            hallColor: '#f8fafc',
        }
        : {
            neighborFill: '#e6e8e3',
            neighborStroke: '#bcc4bb',
            barangayFill: '#f4f5ee',
            barangayStroke: '#b9c6b7',
            municipalStroke: '#0f766e',
            reefStroke: '#0d9488',
            riverStroke: '#3b82f6',
            nationalRoad: '#c2410c',
            provincialRoad: '#b45309',
            localRoad: '#94a3b8',
            labelColor: '#334155',
            hallColor: '#0f172a',
        };
}

export type InteractiveMapPin = {
    id: string;
    code: string;
    title: string;
    subtitle?: string;
    category: string;
    color: string;
    lat: number;
    lng: number;
};

export type BasemapLayerVisibility = {
    roads?: boolean;
    rivers?: boolean;
    boundaries?: boolean;
    labels?: boolean;
};

export type InteractiveMapProps = {
    pins: InteractiveMapPin[];
    selectedPinId?: string | null;
    onSelectPin?: (pinId: string) => void;
    renderOverlays?: (group: L.LayerGroup) => void;
    visibleLayers?: BasemapLayerVisibility;
    disclosure?: string;
    pickMode?: boolean;
    pickedCoords?: { lat: number; lng: number } | null;
    onPickCoords?: (coords: { lat: number; lng: number }) => void;
    heightClass?: string;
    ariaLabel?: string;
    basemapUrl?: string;
};

function makeMarkerIcon(color: string, label: string, selected: boolean) {
    color = /^#[\da-f]{3}(?:[\da-f]{3})?$/i.test(color) ? color : '#176b4a';
    label = label.replace(/[<>&"']/g, '');
    const size = 44;
    const ring = selected ? '0 0 0 4px rgba(200, 155, 60, 0.45), 0 4px 10px rgba(0,0,0,0.35)' : '0 2px 6px rgba(0,0,0,0.28)';
    return L.divIcon({
        className: 'tcds-leaflet-pin',
        iconSize: [size, size],
        iconAnchor: [size / 2, size / 2],
        html: `<div style="width:${size}px;height:${size}px;border-radius:9999px;background:${color};border:2.5px solid #ffffff;box-shadow:${ring};display:flex;align-items:center;justify-content:center;color:#ffffff;font-weight:800;font-size:12px;font-family:var(--font-sans);cursor:pointer;">${label}</div>`,
    });
}

export default function InteractiveReferenceMap({
    pins,
    selectedPinId,
    onSelectPin,
    renderOverlays,
    visibleLayers,
    disclosure = 'Indicative OpenStreetMap (ODbL 1.0) basemap & reference coordinates only. Boundaries are not official cadastral surveys.',
    pickMode = false,
    pickedCoords = null,
    onPickCoords,
    heightClass = 'h-[420px]',
    ariaLabel = 'Interactive map of Talibon, Bohol',
    basemapUrl = DEFAULT_BASEMAP_URL,
}: InteractiveMapProps) {
    const containerRef = useRef<HTMLDivElement | null>(null);
    const mapRef = useRef<L.Map | null>(null);
    const basemapLayerRef = useRef<L.LayerGroup | null>(null);
    const basemapLabelsRef = useRef<L.LayerGroup | null>(null);
    const markersLayerRef = useRef<L.LayerGroup | null>(null);
    const overlaysLayerRef = useRef<L.LayerGroup | null>(null);
    const [openCluster, setOpenCluster] = useState<InteractiveMapPin[] | null>(null);
    const clusterTriggerRef = useRef<HTMLElement | null>(null);
    const closeCluster = () => { setOpenCluster(null); requestAnimationFrame(() => clusterTriggerRef.current?.focus({ preventScroll: true })); };
    const [mapTone, setMapTone] = useState<'night' | 'paper'>('paper');
    const [basemapData, setBasemapData] = useState<BasemapCollection | null>(null);
    const [basemapStatus, setBasemapStatus] = useState<'loading' | 'ready' | 'error'>('loading');
    const [isDarkTheme, setIsDarkTheme] = useState<boolean>(() =>
        typeof document !== 'undefined' && document.documentElement.classList.contains('dark'),
    );

    useEffect(() => {
        if (typeof document === 'undefined') return;
        const root = document.documentElement;
        const syncTheme = () => setIsDarkTheme(root.classList.contains('dark'));
        syncTheme();
        const observer = new MutationObserver(syncTheme);
        observer.observe(root, { attributes: true, attributeFilter: ['class'] });
        return () => observer.disconnect();
    }, []);

    useEffect(() => {
        let cancelled = false;
        setBasemapStatus('loading');
        loadBasemap(basemapUrl)
            .then((data) => {
                if (cancelled) return;
                setBasemapData(data);
                setBasemapStatus('ready');
            })
            .catch(() => {
                if (cancelled) return;
                setBasemapData(null);
                setBasemapStatus('error');
            });
        return () => {
            cancelled = true;
        };
    }, [basemapUrl]);

    useEffect(() => {
        if (!containerRef.current || mapRef.current) return;

        const map = L.map(containerRef.current, {
            center: [TALIBON_CENTER.lat, TALIBON_CENTER.lng],
            zoom: 12,
            minZoom: 10,
            maxZoom: 16,
            maxBounds: TALIBON_BOUNDS,
            maxBoundsViscosity: 0.7,
            zoomControl: false,
            attributionControl: true,
        });

        const basemapPane = map.createPane('basemapPane');
        basemapPane.style.zIndex = '200';
        basemapPane.style.pointerEvents = 'none';

        const labelPane = map.createPane('basemapLabelPane');
        labelPane.style.zIndex = '250';
        labelPane.style.pointerEvents = 'none';

        map.attributionControl.addAttribution(
            '© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap contributors</a> (<a href="https://opendatacommons.org/licenses/odbl/1-0/" target="_blank" rel="noopener noreferrer">ODbL 1.0</a>) · Indicative',
        );
        basemapLayerRef.current = L.layerGroup().addTo(map);
        basemapLabelsRef.current = L.layerGroup().addTo(map);
        overlaysLayerRef.current = L.layerGroup().addTo(map);
        markersLayerRef.current = L.layerGroup().addTo(map);
        mapRef.current = map;

        const resizeObserver = new ResizeObserver(() => map.invalidateSize({ pan: false }));
        resizeObserver.observe(containerRef.current);

        return () => {
            resizeObserver.disconnect();
            map.remove();
            mapRef.current = null;
            basemapLayerRef.current = null;
            basemapLabelsRef.current = null;
            markersLayerRef.current = null;
            overlaysLayerRef.current = null;
        };
    }, []);

    // Render locally served Talibon GeoJSON basemap
    useEffect(() => {
        const map = mapRef.current;
        const group = basemapLayerRef.current;
        const labelsGroup = basemapLabelsRef.current;
        if (!map || !group || !labelsGroup) return;

        group.clearLayers();
        labelsGroup.clearLayers();
        if (!basemapData) return;

        const showRoads = visibleLayers?.roads ?? true;
        const showRivers = visibleLayers?.rivers ?? true;
        const showBoundaries = visibleLayers?.boundaries ?? true;
        const showLabels = visibleLayers?.labels ?? true;

        const useNightPalette = isDarkTheme && mapTone === 'night';
        const palette = getBasemapPalette(useNightPalette);
        const layerOrder = [
            'neighbor_land',
            ...(showBoundaries ? ['reef', 'talibon_boundary', 'talibon_barangay'] : []),
            ...(showRivers ? ['river'] : []),
            ...(showRoads ? ['road'] : []),
        ];

        for (const layerName of layerOrder) {
            const subset = basemapData.features.filter((f) => f.properties?.layer === layerName);
            if (subset.length === 0) continue;

            L.geoJSON(
                { type: 'FeatureCollection', features: subset } as GeoJSON.FeatureCollection,
                {
                    pane: 'basemapPane',
                    interactive: false,
                    style: (feature) => {
                        if (layerName === 'neighbor_land') {
                            return {
                                fillColor: palette.neighborFill,
                                fillOpacity: 0.9,
                                color: palette.neighborStroke,
                                weight: 0.8,
                            };
                        }
                        if (layerName === 'reef') {
                            return {
                                color: palette.reefStroke,
                                weight: 1,
                                opacity: 0.45,
                                dashArray: '3 4',
                                fill: false,
                            };
                        }
                        if (layerName === 'talibon_barangay') {
                            return {
                                fillColor: palette.barangayFill,
                                fillOpacity: 0.96,
                                color: palette.barangayStroke,
                                weight: 0.9,
                                dashArray: '2 2',
                            };
                        }
                        if (layerName === 'talibon_boundary') {
                            return {
                                fillColor: palette.barangayFill,
                                fillOpacity: 0.92,
                                color: palette.municipalStroke,
                                weight: 2,
                                opacity: 0.9,
                            };
                        }
                        if (layerName === 'river') {
                            return {
                                color: palette.riverStroke,
                                weight: 1,
                                opacity: 0.65,
                            };
                        }
                        const roadClass = (feature?.properties as { road_class?: string } | undefined)?.road_class;
                        if (roadClass === 'National Road') {
                            return { color: palette.nationalRoad, weight: 2.2, opacity: 0.9 };
                        }
                        if (roadClass === 'Provincial Road') {
                            return { color: palette.provincialRoad, weight: 1.5, opacity: 0.8 };
                        }
                        return { color: palette.localRoad, weight: 0.8, opacity: 0.55 };
                    },
                },
            ).addTo(group);
        }

        const renderLabels = () => {
            labelsGroup.clearLayers();
            if (!showLabels) return;
            const zoom = map.getZoom();
            const seenNames = new Set<string>();

            for (const f of basemapData.features) {
                const props = f.properties;
                if (!props) continue;
                const key = (props.name ?? '').trim().toLowerCase();

                if (props.layer === 'municipal_hall' && f.geometry.type === 'Point') {
                    if (key) seenNames.add(key);
                    const [lng, lat] = f.geometry.coordinates;
                    const safeName = (props.name ?? '').replace(/[<>&"']/g, '');
                    const isTalibon = Boolean(props.is_talibon);
                    L.marker([lat, lng], {
                        pane: 'basemapLabelPane',
                        interactive: false,
                        keyboard: false,
                        icon: L.divIcon({
                            className: 'tcds-basemap-label',
                            iconSize: [120, 20],
                            iconAnchor: [60, 10],
                            html: `<div style="text-align:center;font-family:var(--font-sans);font-size:${isTalibon ? '11px' : '10px'};font-weight:${isTalibon ? '800' : '600'};letter-spacing:0.04em;text-transform:uppercase;color:${isTalibon ? palette.hallColor : palette.labelColor};text-shadow:${useNightPalette ? '0 1px 3px rgba(0,0,0,0.9)' : '0 1px 2px rgba(255,255,255,0.95)'};white-space:nowrap;">${isTalibon ? '★ ' : ''}${safeName}</div>`,
                        }),
                    }).addTo(labelsGroup);
                } else if (
                    zoom >= 12 &&
                    ((props.layer === 'talibon_barangay' && Array.isArray(props.label_pt)) ||
                        (props.layer === 'place_label' && f.geometry.type === 'Point'))
                ) {
                    if (!key || seenNames.has(key)) continue;
                    seenNames.add(key);
                    const [lng, lat] =
                        props.layer === 'place_label' && f.geometry.type === 'Point'
                            ? f.geometry.coordinates
                            : (props.label_pt as [number, number]);
                    const safeName = (props.name ?? '').replace(/[<>&"']/g, '');
                    L.marker([lat, lng], {
                        pane: 'basemapLabelPane',
                        interactive: false,
                        keyboard: false,
                        icon: L.divIcon({
                            className: 'tcds-basemap-label',
                            iconSize: [96, 16],
                            iconAnchor: [48, 8],
                            html: `<div style="text-align:center;font-family:var(--font-sans);font-size:${zoom >= 13 ? '10px' : '9px'};font-weight:600;color:${palette.labelColor};opacity:${zoom >= 13 ? '0.92' : '0.78'};text-shadow:${useNightPalette ? '0 1px 2px rgba(0,0,0,0.85)' : '0 1px 2px rgba(255,255,255,0.9)'};white-space:nowrap;">${safeName}</div>`,
                        }),
                    }).addTo(labelsGroup);
                }
            }
        };

        renderLabels();
        map.on('zoomend', renderLabels);
        return () => {
            map.off('zoomend', renderLabels);
            group.clearLayers();
            labelsGroup.clearLayers();
        };
    }, [basemapData, isDarkTheme, mapTone, visibleLayers?.roads, visibleLayers?.rivers, visibleLayers?.boundaries, visibleLayers?.labels]);

    // Coordinate pick mode listener
    useEffect(() => {
        const map = mapRef.current;
        if (!map || !pickMode || !onPickCoords) return;

        const onClick = (event: L.LeafletMouseEvent) => {
            onPickCoords({
                lat: Number(event.latlng.lat.toFixed(5)),
                lng: Number(event.latlng.lng.toFixed(5)),
            });
        };
        map.on('click', onClick);
        return () => {
            map.off('click', onClick);
        };
    }, [pickMode, onPickCoords]);

    // Vector reference overlays (CLUP zones, DRRM hazard belts, National Road corridor)
    useEffect(() => {
        const group = overlaysLayerRef.current;
        if (!group) return;
        group.clearLayers();

        renderOverlays?.(group);
    }, [renderOverlays]);

    // Sync markers
    useEffect(() => {
        const group = markersLayerRef.current;
        const map = mapRef.current;
        if (!group || !map) return;
        const renderMarkers = () => {
            group.clearLayers();
            groupMapPins(pins, pin => map.latLngToContainerPoint([pin.lat, pin.lng])).forEach(cluster => {
                const pin = cluster[0];
                const selected = cluster.some(item => item.id === selectedPinId);
                const markerLabel = cluster.length > 1 ? `Select from ${cluster.length} nearby map references` : `${pin.code}: ${pin.title}`;
                const marker = L.marker([pin.lat, pin.lng], {
                    icon: makeMarkerIcon(pin.color, cluster.length > 1 ? String(cluster.length) : String(pins.indexOf(pin) + 1), selected),
                    title: markerLabel,
                }).addTo(group);
                marker.getElement()?.setAttribute('aria-label', markerLabel);
                const tooltip = document.createElement('span');
                tooltip.textContent = cluster.length > 1 ? `${cluster.length} nearby references — open to select` : `${pin.code}: ${pin.title}`;
                marker.bindTooltip(tooltip, { direction: 'top', offset: [0, -22] });
                if (cluster.length === 1) marker.on('click', () => onSelectPin?.(pin.id));
                else marker.on('click', () => { clusterTriggerRef.current = marker.getElement() ?? null; setOpenCluster(cluster); });
            });
            if (pickMode && pickedCoords) L.marker([pickedCoords.lat, pickedCoords.lng], {
                icon: makeMarkerIcon('#c89b3c', '★', true), title: 'Selected map pin location', interactive: false, keyboard: false,
            }).addTo(group);
        };
        renderMarkers();
        map.on('zoomend', renderMarkers);
        return () => { map.off('zoomend', renderMarkers); group.clearLayers(); };
    }, [pins, selectedPinId, onSelectPin, pickMode, pickedCoords]);

    // Pan softly when selected pin changes
    useEffect(() => {
        const map = mapRef.current;
        if (!map || !selectedPinId) return;
        const active = pins.find((p) => p.id === selectedPinId);
        if (active) {
            map.panTo([active.lat, active.lng], { animate: true, duration: 0.45 });
        }
    }, [selectedPinId, pins]);

    return (
        <div
            className={`isolate relative w-full overflow-hidden rounded-xl border border-[var(--border-default)] bg-[var(--surface-recessed)] ${
                mapTone === 'night' ? 'tcds-map-night' : 'tcds-map-paper'
            } ${heightClass}`}
        >
            <div
                ref={containerRef}
                tabIndex={0}
                role="application"
                aria-label={ariaLabel}
                style={{ backgroundColor: isDarkTheme && mapTone === 'night' ? '#0f2336' : '#d6e8f6' }}
                className={`h-full w-full ${pickMode ? 'cursor-crosshair' : ''}`}
            />

            <Dialog open={Boolean(openCluster)} onClose={closeCluster} title="Nearby map references" description="Choose a reference to inspect its recorded metadata.">
                <ul aria-label="Nearby reference records" className="divide-y divide-[var(--border-default)]">
                    {openCluster?.map(pin => <li key={pin.id}><button type="button"
                        onClick={() => { setOpenCluster(null); onSelectPin?.(pin.id); requestAnimationFrame(() => containerRef.current?.focus({ preventScroll: true })); }}
                        className="min-h-11 w-full break-words px-2 py-3 text-left text-sm font-semibold text-[var(--ink-primary)] hover:bg-[var(--surface-hover)]">{pin.code} — {pin.title}</button></li>)}
                </ul>
            </Dialog>

            {/* Dark-mode cartographic tone switch (Night dark-cartography vs Paper daylight OSM) */}
            <div
                role="group"
                aria-label="Map tile tone"
                className="absolute left-3 top-3 z-[400] hidden items-center rounded-lg border border-[var(--border-elevated)] bg-[var(--surface-elevated)]/95 p-0.5 shadow-sm backdrop-blur dark:inline-flex"
            >
                <button
                    type="button"
                    aria-pressed={mapTone === 'paper'}
                    onClick={() => setMapTone('paper')}
                    className={`min-h-8 rounded-md px-2.5 text-xs font-semibold transition-colors ${
                        mapTone === 'paper'
                            ? 'bg-[var(--brand-primary)] text-white'
                            : 'text-[var(--ink-secondary)] hover:text-[var(--ink-primary)]'
                    }`}
                >
                    Paper
                </button>
                <button
                    type="button"
                    aria-pressed={mapTone === 'night'}
                    onClick={() => setMapTone('night')}
                    className={`min-h-8 rounded-md px-2.5 text-xs font-semibold transition-colors ${
                        mapTone === 'night'
                            ? 'bg-[var(--brand-primary)] text-white'
                            : 'text-[var(--ink-secondary)] hover:text-[var(--ink-primary)]'
                    }`}
                >
                    Night
                </button>
            </div>

            {/* Accessible map zoom & recenter controls */}
            <div className="absolute right-3 top-3 z-[400] flex flex-col gap-1.5">
                <button
                    type="button"
                    onClick={() => mapRef.current?.zoomIn()}
                    aria-label="Zoom in map"
                    className="flex h-10 w-10 items-center justify-center rounded-lg border border-[var(--border-elevated)] bg-[var(--surface-elevated)] text-[var(--ink-primary)] shadow-sm transition-colors hover:bg-[var(--surface-hover)]"
                >
                    <Plus size={16} aria-hidden="true" />
                </button>
                <button
                    type="button"
                    onClick={() => mapRef.current?.zoomOut()}
                    aria-label="Zoom out map"
                    className="flex h-10 w-10 items-center justify-center rounded-lg border border-[var(--border-elevated)] bg-[var(--surface-elevated)] text-[var(--ink-primary)] shadow-sm transition-colors hover:bg-[var(--surface-hover)]"
                >
                    <Minus size={16} aria-hidden="true" />
                </button>
                <button
                    type="button"
                    onClick={() => mapRef.current?.setView([TALIBON_CENTER.lat, TALIBON_CENTER.lng], 12)}
                    aria-label="Center map on Talibon, Bohol"
                    title="Center on Talibon, Bohol"
                    className="flex h-10 w-10 items-center justify-center rounded-lg border border-[var(--border-elevated)] bg-[var(--surface-elevated)] text-[var(--ink-primary)] shadow-sm transition-colors hover:bg-[var(--surface-hover)]"
                >
                    <LocateFixed size={16} aria-hidden="true" />
                </button>
            </div>

            {/* Coordinate & municipality badge — positioned above Leaflet attribution on mobile */}
            <div className="pointer-events-none absolute bottom-14 left-2.5 z-[400] max-w-[calc(100%-1.25rem)] truncate rounded-lg border border-[var(--border-elevated)] bg-[var(--surface-elevated)]/95 px-2.5 py-1 text-[11px] shadow-sm backdrop-blur sm:bottom-3 sm:left-3 sm:px-3 sm:py-1.5 sm:text-xs">
                <span className="font-bold text-[var(--ink-primary)]">Talibon, Bohol</span>
                <span className="mx-1 text-[var(--ink-secondary)]">·</span>
                <span className="font-mono text-[var(--ink-secondary)]">10.151° N, 124.327° E</span>
                <span className="hidden sm:inline">
                    <span className="mx-1.5 text-[var(--ink-secondary)]">·</span>
                    <span className="text-[var(--ink-secondary)]">25 Barangays</span>
                </span>
            </div>

            {(!pickMode || basemapStatus === 'error') && (
                <div className="pointer-events-none absolute left-3 right-16 top-14 z-[400] rounded-lg bg-[var(--surface-elevated)]/95 px-3 py-2 text-xs text-[var(--ink-primary)] shadow-sm backdrop-blur sm:right-auto sm:max-w-xs">
                    {basemapStatus === 'error'
                        ? 'Local Talibon basemap unavailable — showing reference coordinates only.'
                        : disclosure}
                </div>
            )}
        </div>
    );
}

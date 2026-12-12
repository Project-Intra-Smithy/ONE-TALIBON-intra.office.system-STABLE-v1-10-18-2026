import PlanningDeleteAction from '../../components/planning/PlanningDeleteAction';
import MapExplorerControls from '../../components/maps/MapExplorerControls';
import MapGalleryCard from '../../components/maps/MapGalleryCard';
import MapStudioView from '../../components/maps/MapStudioView';
import MapPlateDialog from '../../components/maps/MapPlateDialog';
import InteractiveReferenceMap from '../../components/maps/InteractiveReferenceMap';
import {
    PUBLIC_REFERENCE_PLATES,
    TALIBON_BARANGAYS,
    type PublicReferencePlate,
} from '../../data/talibonReferenceCatalog';
import { Link, router } from '@inertiajs/react';
import { BookOpen, Download, ExternalLink, Eye, FileText, Layers, Map, MapPin, Plus } from 'lucide-react';
import { type FormEvent, useMemo, useState } from 'react';
import PageFrame from '../../components/PageFrame';
import PageHeader from '../../components/PageHeader';
import SupportingDocsPanel, {
    type ServerPlanningAttachment,
} from '../../components/planning/SupportingDocsPanel';
import PortalWorkspaceNav from '../../components/portal/PortalWorkspaceNav';
import Button from '../../components/ui/Button';
import AppLayout from '../../layouts/AppLayout';
import type { PlanningPermissions } from '../Plans/Index';

export type ServerPlanningMap = {
    id: string;
    dbId: number;
    developmentPlanId?: number | null;
    plateAttachmentId?: number | null;
    platePreviewUrl?: string | null;
    sourceAttribution?: string | null;
    effectivePeriod?: string | null;
    authority?: string | null;
    legendNotes?: string | null;
    canEdit?: boolean;
    canDelete?: boolean;
    canUploadAttachments?: boolean;
    code: string;
    title: string;
    category: string;
    planCode: string;
    scale: string;
    crs: string;
    coverage: string;
    updatedYear: number | null;
    status: string;
    provenanceStatus: string;
    summary: string;
    centerLat: number | null;
    centerLng: number | null;
    defaultZoom: number | null;
    barangays: string[];
    relatedPlanCodes: string[];
    relatedPpaCodes: string[];
};

type Props = {
    planOptions?: Array<{ id: number; code: string; title: string }>;
    planningMaps?: ServerPlanningMap[];
    attachments?: ServerPlanningAttachment[];
    planningPermissions?: PlanningPermissions;
};

const categories = [
    'All',
    'Macro & Spatial',
    'Hazard & DRRM',
    'Infrastructure & Utilities',
    'Social & Economic',
    'Environment & Coastal',
];

function hasValidCoords(map: Pick<ServerPlanningMap, 'centerLat' | 'centerLng'>): boolean {
    return (
        map.centerLat !== null &&
        map.centerLng !== null &&
        Number.isFinite(map.centerLat) &&
        Number.isFinite(map.centerLng) &&
        Math.abs(map.centerLat) <= 90 &&
        Math.abs(map.centerLng) <= 180
    );
}

function formatCoords(map: Pick<ServerPlanningMap, 'centerLat' | 'centerLng'>): string {
    return hasValidCoords(map)
        ? `${map.centerLat!.toFixed(4)}° N, ${map.centerLng!.toFixed(4)}° E`
        : 'Coordinates not supplied';
}

export default function PlanningMapsIndex({
    planningMaps = [],
    attachments = [],
    planOptions = [],
    planningPermissions,
}: Props) {
    const [hiddenPinCategories, setHiddenPinCategories] = useState<string[]>([]);
    const [showRoads, setShowRoads] = useState(true);
    const [showRivers, setShowRivers] = useState(true);
    const [showBoundaries, setShowBoundaries] = useState(true);
    const [showLabels, setShowLabels] = useState(true);

    const [selectedCategory, setSelectedCategory] = useState('All');
    const [searchQuery, setSearchQuery] = useState(() =>
        typeof window === 'undefined' ? '' : new URLSearchParams(window.location.search).get('search') ?? '',
    );
    const [selectedMapCode, setSelectedMapCode] = useState<string | null>(
        planningMaps[0]?.code ?? null,
    );
    const [selectedReferenceCode, setSelectedReferenceCode] = useState<string | null>(
        PUBLIC_REFERENCE_PLATES[0]?.code ?? null,
    );
    const [expandedPlateCode, setExpandedPlateCode] = useState<string | null>(null);
    const [expandedRefPlate, setExpandedRefPlate] = useState<PublicReferencePlate | null>(null);
    const [showCreateModal, setShowCreateModal] = useState(false);
    const [editingMap, setEditingMap] = useState<ServerPlanningMap | null>(null);
    const [mapCode, setMapCode] = useState('');
    const [title, setTitle] = useState('');
    const [category, setCategory] = useState('Macro & Spatial');
    const [planCode, setPlanCode] = useState('CLUP 2020–2029');
    const [scale, setScale] = useState('1:25,000');
    const [crs, setCrs] = useState('PRS92 / Luzon 1911');
    const [coverage, setCoverage] = useState('Municipality-wide (25 Barangays)');
    const [status, setStatus] = useState('For Review');
    const [summary, setSummary] = useState('');
    const [barangaysInput, setBarangaysInput] = useState('Poblacion, San Jose');
    const [busy, setBusy] = useState(false);
    const [submissionError, setSubmissionError] = useState('');
    const [dossier, setDossier] = useState<Record<string, string>>({});
    const [coordinateInput, setCoordinateInput] = useState({ lat: '', lng: '' });
    const [coordinates, setCoordinates] = useState({ lat: 10.1531, lng: 124.3268 });

    const attachmentsById = useMemo(
        () => new globalThis.Map(attachments.map((att) => [att.attachmentId, att])),
        [attachments],
    );

    const filteredMaps = useMemo(() => {
        const query = searchQuery.trim().toLowerCase();
        return planningMaps.filter((map) => {
            const matchesCategory =
                selectedCategory === 'All' || map.category === selectedCategory;
            const searchable = [
                map.code,
                map.title,
                map.category,
                map.planCode,
                map.coverage,
                ...(map.barangays ?? []),
            ]
                .join(' ')
                .toLowerCase();
            return matchesCategory && (!query || searchable.includes(query));
        });
    }, [planningMaps, selectedCategory, searchQuery]);

    const filteredReferencePlates = useMemo(() => {
        const query = searchQuery.trim().toLowerCase();
        return PUBLIC_REFERENCE_PLATES.filter((plate) => {
            const matchesCategory =
                selectedCategory === 'All' || plate.category === selectedCategory;
            const searchable = [
                plate.code,
                plate.title,
                plate.category,
                plate.coverage,
                plate.sourceLabel,
                ...plate.barangays,
            ]
                .join(' ')
                .toLowerCase();
            return matchesCategory && (!query || searchable.includes(query));
        });
    }, [selectedCategory, searchQuery]);

    const selectedMap =
        filteredMaps.find((m) => m.code === selectedMapCode) ?? filteredMaps[0] ?? null;

    const selectedPlateAttachment = selectedMap?.plateAttachmentId
        ? attachmentsById.get(selectedMap.plateAttachmentId) ?? null
        : null;
    const selectedPlateIsPdf = selectedPlateAttachment?.mimeType === 'application/pdf';

    const mapPinCategories = useMemo(
        () => [
            ...new Set([
                ...PUBLIC_REFERENCE_PLATES.map((plate) => plate.category),
                ...planningMaps.map((map) => map.category),
            ]),
        ],
        [planningMaps],
    );

    const explorerPins = useMemo(() => {
        const refPins = filteredReferencePlates
            .filter((plate) => !hiddenPinCategories.includes(plate.category))
            .map((plate) => ({
                id: `ref:${plate.code}`,
                code: plate.code,
                title: plate.title,
                category: plate.category,
                color: plate.color,
                lat: plate.lat,
                lng: plate.lng,
            }));
        const recordPins = filteredMaps
            .filter(
                (map) =>
                    !hiddenPinCategories.includes(map.category) &&
                    hasValidCoords(map),
            )
            .map((map) => ({
                id: `rec:${map.code}`,
                code: map.code,
                title: map.title,
                category: map.category,
                color: '#176b4a',
                lat: map.centerLat!,
                lng: map.centerLng!,
            }));
        return [...refPins, ...recordPins];
    }, [filteredReferencePlates, filteredMaps, hiddenPinCategories]);

    const activeExplorerPinId = selectedReferenceCode
        ? `ref:${selectedReferenceCode}`
        : selectedMap && hasValidCoords(selectedMap)
          ? `rec:${selectedMap.code}`
          : null;

    const openMapStudio = (map: ServerPlanningMap | null) => {
        setDossier({
            development_plan_id: String(map?.developmentPlanId ?? ''),
            plate_attachment_id: String(map?.plateAttachmentId ?? ''),
            source_attribution: map?.sourceAttribution ?? '',
            effective_period: map?.effectivePeriod ?? '',
            authority: map?.authority ?? '',
            legend_notes: map?.legendNotes ?? '',
        });
        setCoordinateInput({
            lat: map?.centerLat == null ? '' : String(map.centerLat),
            lng: map?.centerLng == null ? '' : String(map.centerLng),
        });
        setEditingMap(map);
        setSubmissionError('');
        setMapCode(map?.code ?? '');
        setTitle(map?.title ?? '');
        setCategory(map?.category ?? 'Macro & Spatial');
        setPlanCode(map?.planCode ?? '');
        setScale(map?.scale === 'Not supplied' ? '' : map?.scale ?? '');
        setCrs(map?.crs === 'Not supplied' ? '' : map?.crs ?? '');
        setCoverage(map?.coverage === 'Not supplied' ? '' : map?.coverage ?? '');
        setStatus(map?.status ?? 'For Review');
        setSummary(map?.summary ?? '');
        setBarangaysInput(map?.barangays.join(', ') ?? '');
        setCoordinates({
            lat: map?.centerLat ?? 10.151,
            lng: map?.centerLng ?? 124.327,
        });
        setShowCreateModal(true);
    };

    const handleCreateMap = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (!mapCode.trim() || !title.trim() || busy) return;
        setSubmissionError('');
        setBusy(true);

        const barangays = barangaysInput
            .split(',')
            .map((b) => b.trim())
            .filter(Boolean);

        const data = {
            development_plan_id: dossier.development_plan_id
                ? Number(dossier.development_plan_id)
                : null,
            plate_attachment_id: dossier.plate_attachment_id
                ? Number(dossier.plate_attachment_id)
                : null,
            source_attribution: dossier.source_attribution || null,
            effective_period: dossier.effective_period || null,
            authority: dossier.authority || null,
            legend_notes: dossier.legend_notes || null,
            map_code: mapCode.trim(),
            title: title.trim(),
            category,
            plan_code: planCode.trim(),
            scale: scale.trim() || null,
            crs: crs.trim() || null,
            coverage: coverage.trim() || null,
            status,
            summary: summary.trim() || undefined,
            barangays,
            center_lat: coordinateInput.lat === '' ? null : coordinateInput.lat,
            center_lng: coordinateInput.lng === '' ? null : coordinateInput.lng,
        };
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setMapCode('');
                setTitle('');
                setSummary('');
                setShowCreateModal(false);
            },
            onError: (errors: Record<string, string>) =>
                setSubmissionError(Object.values(errors).join(' ')),
            onFinish: () => setBusy(false),
        };
        if (editingMap) router.put(`/planning-maps/${editingMap.dbId}`, data, options);
        else router.post('/planning-maps', data, options);
    };

    const editingPlateAttachments = editingMap
        ? attachments.filter(
              (a) =>
                  a.parentType === 'map' &&
                  a.parentRecordId === editingMap.dbId &&
                  a.category === 'cartographic_plate',
          )
        : [];
    const linkedEditingPlate = dossier.plate_attachment_id
        ? editingPlateAttachments.find(
              (a) => String(a.attachmentId) === dossier.plate_attachment_id,
          ) ?? null
        : null;

    return (
        <AppLayout title="Planning Maps Atlas">
            <PageFrame
                width="wide"
                density="compact"
                className="civic-page ot-r6-modules max-w-[1480px]"
            >
                <PageHeader
                    eyebrow="Municipality of Talibon · Spatial Planning Reference"
                    title="Planning Maps Atlas"
                    description="Interactive Talibon basemap, open-licensed geographic reference plates, and municipal planning map records linked to development plans and PPAs."
                    icon={Map}
                    aside={
                        <div className="flex flex-wrap items-center gap-2">
                            <Link
                                href="/development-plans"
                                className="municipal-action inline-flex min-h-9 items-center gap-1.5 px-3 text-xs font-semibold"
                            >
                                <BookOpen size={14} aria-hidden="true" /> Development Plans
                            </Link>
                            {planningPermissions?.canDesignateStaff && (
                                <Link
                                    href="/development-plans?staff=1"
                                    className="municipal-secondary-button"
                                >
                                    Staff Scopes
                                </Link>
                            )}
                            {planningPermissions?.canManageMaps && (
                                <Button
                                    type="button"
                                    variant="primary"
                                    size="sm"
                                    icon={<Plus className="h-3.5 w-3.5" />}
                                    onClick={() => openMapStudio(null)}
                                >
                                    Register Map Plate
                                </Button>
                            )}
                        </div>
                    }
                />

                {submissionError && !showCreateModal && (
                    <p
                        role="alert"
                        className="rounded-lg border border-[var(--status-danger-border)] bg-[var(--status-danger-bg)] p-3 text-sm text-[var(--status-danger-fg)]"
                    >
                        {submissionError}
                    </p>
                )}
                <PortalWorkspaceNav
                    current="availablePlanningMaps"
                    destinations={['developmentPlans', 'availablePlanningMaps', 'ppas']}
                />

                <div
                    role="note"
                    data-provenance-status="awaiting_official_gis"
                    className="rounded-lg border border-amber-300 bg-amber-50/90 px-3.5 py-2.5 text-xs leading-5 text-amber-950 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200"
                >
                    <strong>Spatial Reference Disclosure (Awaiting Official GIS):</strong> The interactive basemap uses locally hosted OpenStreetMap vector data (ODbL 1.0) and public reference plates use verified Wikimedia Commons (CC BY-SA 4.0) sources. They are indicative planning references and do not constitute certified cadastral surveys or legally binding zoning clearances until official MPDO/DHSUD GIS layers are supplied.
                </div>

                <div className="municipal-panel flex flex-wrap items-center justify-between gap-3 p-3">
                    <div
                        role="group"
                        aria-label="Map thematic category filter"
                        className="flex flex-wrap gap-1.5"
                    >
                        {categories.map((cat) => (
                            <button
                                key={cat}
                                type="button"
                                aria-pressed={selectedCategory === cat}
                                onClick={() => setSelectedCategory(cat)}
                                className={`min-h-11 rounded-md px-2.5 text-xs font-semibold transition ${
                                    selectedCategory === cat
                                        ? 'bg-[var(--municipal-brand)] text-white'
                                        : 'border border-[var(--municipal-border)] bg-[var(--municipal-surface)] text-[var(--municipal-text)] hover:bg-[var(--municipal-hover)]'
                                }`}
                            >
                                {cat}
                            </button>
                        ))}
                    </div>
                    <input
                        type="search"
                        aria-label="Search planning maps"
                        value={searchQuery}
                        onChange={(e) => setSearchQuery(e.target.value)}
                        placeholder="Search map code, barangay, or plan…"
                        className="min-h-11 w-full rounded-md border border-[var(--municipal-border-strong)] bg-[var(--municipal-surface)] px-3 text-xs text-[var(--municipal-text)] sm:w-64"
                    />
                </div>

                <div className="space-y-5">
                    {/* 1. Interactive Talibon Basemap Explorer FIRST */}
                    <section
                        id="planning-map-explorer"
                        aria-label="Planning map explorer"
                        className="tcds-card p-4"
                    >
                        <div className="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                            <div>
                                <h2 className="text-sm font-bold text-[var(--municipal-text)]">
                                    Interactive Talibon Planning Map Explorer
                                </h2>
                                <p className="text-xs text-[var(--municipal-muted)]">
                                    Locally served OpenStreetMap (ODbL 1.0) roads, rivers, coastline, reefs, and barangay labels with clickable reference pins.
                                </p>
                            </div>
                            <span className="text-xs font-semibold text-[var(--municipal-muted)]">
                                {explorerPins.length} plotted {explorerPins.length === 1 ? 'pin' : 'pins'}
                            </span>
                        </div>
                        <div className="grid w-full min-w-0 gap-4 lg:grid-cols-[minmax(0,1.85fr)_minmax(290px,0.85fr)]">
                            <InteractiveReferenceMap
                                pins={explorerPins}
                                selectedPinId={activeExplorerPinId}
                                visibleLayers={{
                                    roads: showRoads,
                                    rivers: showRivers,
                                    boundaries: showBoundaries,
                                    labels: showLabels,
                                }}
                                onSelectPin={(pinId) => {
                                    if (pinId.startsWith('ref:')) {
                                        const code = pinId.slice(4);
                                        const refPlate = PUBLIC_REFERENCE_PLATES.find(
                                            (p) => p.code === code,
                                        );
                                        if (refPlate) {
                                            setSelectedReferenceCode(refPlate.code);
                                            setExpandedRefPlate(refPlate);
                                        }
                                        return;
                                    }
                                    if (pinId.startsWith('rec:')) {
                                        setSelectedReferenceCode(null);
                                        setSelectedMapCode(pinId.slice(4));
                                    }
                                }}
                                ariaLabel="Interactive planning reference coordinates"
                            />
                            <aside className="tcds-card p-4">
                                <MapExplorerControls
                                    overlays={[
                                        {
                                            label: 'Road Network (OSM)',
                                            checked: showRoads,
                                            onChange: () => setShowRoads((v) => !v),
                                        },
                                        {
                                            label: 'Rivers & Waterways (OSM)',
                                            checked: showRivers,
                                            onChange: () => setShowRivers((v) => !v),
                                        },
                                        {
                                            label: 'Coastline, Reefs & Barangays (OSM)',
                                            checked: showBoundaries,
                                            onChange: () => setShowBoundaries((v) => !v),
                                        },
                                        {
                                            label: 'Place & Barangay Labels (OSM)',
                                            checked: showLabels,
                                            onChange: () => setShowLabels((v) => !v),
                                        },
                                    ]}
                                    unavailableOverlays={[
                                        'CLUP Land Use Zones',
                                        'Flood & Landslide Advisories',
                                    ]}
                                    unavailableReason="Official municipal thematic GIS overlays are awaiting MPDO/PPDO supply and are not fabricated here."
                                    categories={mapPinCategories.map((label) => ({
                                        label,
                                        checked: !hiddenPinCategories.includes(label),
                                        color:
                                            PUBLIC_REFERENCE_PLATES.find((p) => p.category === label)
                                                ?.color ?? '#176b4a',
                                        onChange: () =>
                                            setHiddenPinCategories((previous) =>
                                                previous.includes(label)
                                                    ? previous.filter((c) => c !== label)
                                                    : [...previous, label],
                                            ),
                                    }))}
                                />
                            </aside>
                        </div>
                    </section>

                    {/* 2. Lawful Open-Licensed Public Geographic Reference Plates */}
                    <section
                        aria-label="Public geographic reference plates"
                        className="space-y-3"
                    >
                        <div className="flex flex-wrap items-baseline justify-between gap-2">
                            <div>
                                <h2 className="text-sm font-bold text-[var(--municipal-text)]">
                                    Public Geographic Reference Plates (Indicative · Read-Only)
                                </h2>
                                <p className="text-xs text-[var(--municipal-muted)]">
                                    Open-licensed Wikimedia Commons (CC BY-SA 4.0) plates, local OpenStreetMap (ODbL 1.0) vector basemap, and external PPDO Bohol portals. Distinct from official municipal registry records below.
                                </p>
                            </div>
                            <span className="text-xs font-semibold text-[var(--municipal-muted)]">
                                {filteredReferencePlates.length} reference{' '}
                                {filteredReferencePlates.length === 1 ? 'plate' : 'plates'}
                            </span>
                        </div>
                        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                            {filteredReferencePlates.map((plate) => (
                                <MapGalleryCard
                                    key={plate.code}
                                    code={plate.code}
                                    title={plate.title}
                                    description={plate.description}
                                    category={plate.category}
                                    status="Indicative Reference"
                                    imageUrl={plate.imageUrl}
                                    plateStatusLabel="External portal / vector reference — open details for source link."
                                    effectivePeriod={plate.licenseLabel}
                                    updatedLabel={
                                        plate.scale !== 'Not specified in source'
                                            ? plate.scale
                                            : undefined
                                    }
                                    selected={selectedReferenceCode === plate.code}
                                    inspectLabel={`View reference plate for ${plate.title}`}
                                    actionLabel={plate.imageUrl ? 'View Plate' : 'View Reference'}
                                    onInspect={() => {
                                        setSelectedReferenceCode(plate.code);
                                        setExpandedRefPlate(plate);
                                    }}
                                    onLocate={() => {
                                        setSelectedReferenceCode(plate.code);
                                        document
                                            .getElementById('planning-map-explorer')
                                            ?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                                    }}
                                />
                            ))}
                        </div>
                    </section>

                    {/* 3. Accessible Municipal Planning Map Registry (Server Records) */}
                    <section
                        aria-label="Planning map catalog"
                        className="space-y-3"
                    >
                        <div className="flex flex-wrap items-baseline justify-between gap-2">
                            <div>
                                <h2 className="text-sm font-bold text-[var(--municipal-text)]">
                                    Municipal Planning Map Registry (Server Records)
                                </h2>
                                <p className="text-xs text-[var(--municipal-muted)]">
                                    Authorized municipal map records linked to Development Plans, PPAs, and protected Supporting Documents.
                                </p>
                            </div>
                            <span className="text-xs font-semibold text-[var(--municipal-muted)]">
                                {filteredMaps.length}{' '}
                                {filteredMaps.length === 1 ? 'record' : 'records'}
                            </span>
                        </div>
                        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                            {filteredMaps.map((map) => {
                                const linkedAtt = map.plateAttachmentId
                                    ? attachmentsById.get(map.plateAttachmentId) ?? null
                                    : null;
                                const isPdfPlate = linkedAtt?.mimeType === 'application/pdf';
                                const coordsOk = hasValidCoords(map);
                                return (
                                    <MapGalleryCard
                                        key={map.code}
                                        code={map.code}
                                        title={map.title}
                                        description={map.summary || 'No summary supplied.'}
                                        category={map.category}
                                        status={map.status}
                                        imageUrl={
                                            map.platePreviewUrl && !isPdfPlate
                                                ? map.platePreviewUrl
                                                : undefined
                                        }
                                        isPdf={Boolean(map.platePreviewUrl && isPdfPlate)}
                                        plateStatusLabel="No cartographic plate attached yet."
                                        effectivePeriod={map.effectivePeriod ?? undefined}
                                        updatedLabel={
                                            map.updatedYear
                                                ? `Updated ${map.updatedYear}`
                                                : undefined
                                        }
                                        selected={
                                            selectedReferenceCode === null &&
                                            selectedMap?.code === map.code
                                        }
                                        onInspect={() => {
                                            setSelectedReferenceCode(null);
                                            setSelectedMapCode(map.code);
                                            setExpandedPlateCode(map.code);
                                        }}
                                        onEdit={
                                            map.canEdit ? () => openMapStudio(map) : undefined
                                        }
                                        managementActions={
                                            map.canDelete ? (
                                                <PlanningDeleteAction
                                                    title={map.code}
                                                    busy={busy}
                                                    disabledReason={
                                                        map.status !== 'Draft'
                                                            ? 'Only draft maps can be deleted.'
                                                            : undefined
                                                    }
                                                    onDelete={() => {
                                                        setBusy(true);
                                                        setSubmissionError('');
                                                        router.delete(
                                                            `/planning-maps/${map.dbId}`,
                                                            {
                                                                preserveScroll: true,
                                                                onError: (errors) =>
                                                                    setSubmissionError(
                                                                        Object.values(errors).join(
                                                                            ' ',
                                                                        ),
                                                                    ),
                                                                onFinish: () => setBusy(false),
                                                            },
                                                        );
                                                    }}
                                                />
                                            ) : undefined
                                        }
                                        onLocate={
                                            coordsOk
                                                ? () => {
                                                      setSelectedReferenceCode(null);
                                                      setSelectedMapCode(map.code);
                                                      document
                                                          .getElementById('planning-map-explorer')
                                                          ?.scrollIntoView({
                                                              behavior: 'smooth',
                                                              block: 'center',
                                                          });
                                                  }
                                                : undefined
                                        }
                                    />
                                );
                            })}
                        </div>
                        {filteredMaps.length === 0 && (
                            <div className="municipal-panel border-dashed p-6 text-center text-xs text-[var(--municipal-muted)]">
                                No municipal planning map records match the selected category or search query.
                            </div>
                        )}
                    </section>

                    {/* 4. Selected Record Detail, Genuine Plate Preview (when attached), & Protected Attachments */}
                    <section
                        aria-label="Selected map plate viewer"
                        className="tcds-card p-4"
                    >
                        {selectedMap ? (
                            <div>
                                <div className="flex flex-wrap items-start justify-between gap-3 border-b border-[var(--municipal-border)] pb-3">
                                    <div>
                                        <div className="flex flex-wrap items-center gap-2 text-[11px] font-bold uppercase tracking-wider text-[var(--brand-ink)]">
                                            <span>{selectedMap.code}</span>
                                            <span>·</span>
                                            <span>{selectedMap.category}</span>
                                            <span>·</span>
                                            <span>Provenance: {selectedMap.provenanceStatus}</span>
                                        </div>
                                        <h2 className="mt-1 text-base font-bold text-[var(--municipal-text)]">
                                            {selectedMap.title}
                                        </h2>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="rounded-full border border-[var(--municipal-border-strong)] px-2.5 py-1 text-xs font-semibold text-[var(--municipal-text)]">
                                            {selectedMap.status}
                                        </span>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="secondary"
                                            onClick={() => setExpandedPlateCode(selectedMap.code)}
                                        >
                                            <Eye size={14} aria-hidden="true" />
                                            <span>
                                                {selectedMap.platePreviewUrl
                                                    ? 'Open Full Plate'
                                                    : 'Inspect Record Details'}
                                            </span>
                                        </Button>
                                    </div>
                                </div>

                                {selectedMap.platePreviewUrl ? (
                                    <div className="mt-3 overflow-hidden rounded-xl border border-[var(--municipal-border-strong)] bg-[var(--municipal-surface-subtle)] p-3">
                                        <div className="mb-2 flex flex-wrap items-center justify-between gap-2 text-xs text-[var(--municipal-muted)]">
                                            <span className="font-semibold text-[var(--municipal-text)]">
                                                Authorized Cartographic Plate:{' '}
                                                {selectedPlateAttachment?.title ?? selectedMap.title}
                                            </span>
                                            <div className="flex flex-wrap items-center gap-2">
                                                <a
                                                    className="municipal-secondary-button"
                                                    href={selectedMap.platePreviewUrl}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                >
                                                    <ExternalLink size={14} aria-hidden="true" />
                                                    <span>
                                                        {selectedPlateIsPdf
                                                            ? 'Open Private PDF'
                                                            : 'Open Private Plate'}
                                                    </span>
                                                </a>
                                                {selectedPlateAttachment?.downloadUrl && (
                                                    <a
                                                        className="municipal-primary-button"
                                                        href={selectedPlateAttachment.downloadUrl}
                                                        download={selectedPlateAttachment.fileName}
                                                    >
                                                        <Download size={14} aria-hidden="true" />
                                                        <span>Download</span>
                                                    </a>
                                                )}
                                            </div>
                                        </div>
                                        {selectedPlateIsPdf ? (
                                            <iframe
                                                src={selectedMap.platePreviewUrl}
                                                title={`${selectedMap.title} private PDF cartographic plate`}
                                                className="h-[420px] w-full rounded-lg border border-[var(--municipal-border)] bg-white"
                                            />
                                        ) : (
                                            <img
                                                src={selectedMap.platePreviewUrl}
                                                alt={`${selectedMap.title} authorized cartographic plate`}
                                                className="max-h-[420px] w-full rounded-lg border border-[var(--municipal-border)] bg-white object-contain"
                                            />
                                        )}
                                    </div>
                                ) : (
                                    <div className="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-dashed border-[var(--municipal-border-strong)] bg-[var(--municipal-surface-subtle)] px-4 py-3 text-xs text-[var(--municipal-muted)]">
                                        <div className="flex items-start gap-2.5">
                                            <FileText
                                                size={16}
                                                aria-hidden="true"
                                                className="mt-0.5 shrink-0 text-[var(--brand-ink)]"
                                            />
                                            <div>
                                                <p className="font-semibold text-[var(--municipal-text)]">
                                                    No cartographic plate attached to this record yet.
                                                </p>
                                                <p className="mt-0.5 leading-5">
                                                    {selectedMap.canUploadAttachments
                                                        ? 'Upload an official image or PDF in Supporting Documents below (Category: Cartographic Plate), then link it in Edit.'
                                                        : 'Record metadata, linked plans/PPAs, and supporting documents are shown below.'}
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                )}

                                {selectedMap.summary && (
                                    <p className="mt-3 text-xs leading-5 text-[var(--municipal-text)]">
                                        {selectedMap.summary}
                                    </p>
                                )}

                                <dl className="mt-3 grid gap-2.5 sm:grid-cols-2 lg:grid-cols-4">
                                    <div className="rounded-lg bg-[var(--municipal-surface-subtle)] p-2.5 text-xs">
                                        <dt className="flex items-center gap-1 text-[10px] font-bold uppercase text-[var(--municipal-muted)]">
                                            <Layers size={12} /> Coverage &amp; Scale
                                        </dt>
                                        <dd className="mt-1 font-semibold text-[var(--municipal-text)]">
                                            {selectedMap.coverage} · {selectedMap.scale}
                                        </dd>
                                    </div>
                                    <div className="rounded-lg bg-[var(--municipal-surface-subtle)] p-2.5 text-xs">
                                        <dt className="flex items-center gap-1 text-[10px] font-bold uppercase text-[var(--municipal-muted)]">
                                            <MapPin size={12} /> Coordinates &amp; CRS
                                        </dt>
                                        <dd className="mt-1 font-semibold text-[var(--municipal-text)]">
                                            {formatCoords(selectedMap)} · {selectedMap.crs}
                                        </dd>
                                    </div>
                                    <div className="rounded-lg bg-[var(--municipal-surface-subtle)] p-2.5 text-xs">
                                        <dt className="flex items-center gap-1 text-[10px] font-bold uppercase text-[var(--municipal-muted)]">
                                            <MapPin size={12} /> Covered Barangays
                                        </dt>
                                        <dd className="mt-1 font-semibold text-[var(--municipal-text)]">
                                            {(selectedMap.barangays ?? []).join(', ') || 'Not supplied'}
                                        </dd>
                                    </div>
                                    <div className="rounded-lg bg-[var(--municipal-surface-subtle)] p-2.5 text-xs">
                                        <dt className="text-[10px] font-bold uppercase text-[var(--municipal-muted)]">
                                            Linked Plans &amp; PPAs
                                        </dt>
                                        <dd className="mt-1 font-semibold text-[var(--municipal-text)]">
                                            <ul className="flex flex-wrap gap-x-3">
                                                {(selectedMap.relatedPlanCodes?.length
                                                    ? selectedMap.relatedPlanCodes
                                                    : [selectedMap.planCode]
                                                )
                                                    .filter(Boolean)
                                                    .map((code) => (
                                                        <li key={code}>
                                                            <Link
                                                                className="inline-flex min-h-9 items-center underline"
                                                                href={`/development-plans?search=${encodeURIComponent(code)}`}
                                                            >
                                                                {code}
                                                            </Link>
                                                        </li>
                                                    ))}
                                                {(selectedMap.relatedPpaCodes ?? []).map((code) => (
                                                    <li key={code}>
                                                        <Link
                                                            className="inline-flex min-h-9 items-center underline"
                                                            href={`/ppas?search=${encodeURIComponent(code)}`}
                                                        >
                                                            {code}
                                                        </Link>
                                                    </li>
                                                ))}
                                            </ul>
                                        </dd>
                                    </div>
                                </dl>

                                <SupportingDocsPanel
                                    parentType="map"
                                    parentCode={selectedMap.code}
                                    parentRecordId={selectedMap.dbId}
                                    attachments={attachments}
                                    canUpload={Boolean(selectedMap?.canUploadAttachments)}
                                    canManageExecutive={Boolean(
                                        planningPermissions?.canViewExecutiveAttachments,
                                    )}
                                    canDelete={Boolean(planningPermissions?.isMpdcHead)}
                                />
                            </div>
                        ) : (
                            <p className="p-6 text-center text-xs text-[var(--municipal-muted)]">
                                Select a municipal map record from the registry above to inspect metadata and supporting documents.
                            </p>
                        )}
                    </section>
                </div>
            </PageFrame>

            {/* Municipal Registry Record Detail / Genuine Attached Plate Dialog */}
            {expandedPlateCode !== null &&
                expandedPlateCode === selectedMap?.code &&
                selectedMap && (
                    <MapPlateDialog
                        key={selectedMap.code}
                        open
                        onClose={() => setExpandedPlateCode(null)}
                        title={selectedMap.title}
                        description={
                            selectedMap.platePreviewUrl
                                ? 'Authorized private cartographic plate attached to this municipal planning record.'
                                : 'Municipal planning map record metadata. No cartographic plate file is attached yet.'
                        }
                        status={selectedMap.status}
                        category={selectedMap.category}
                        imageUrl={selectedMap.platePreviewUrl ?? undefined}
                        downloadUrl={selectedPlateAttachment?.downloadUrl}
                        filename={selectedPlateAttachment?.fileName}
                        isPdf={selectedPlateIsPdf}
                        hasPlate={Boolean(selectedMap.platePreviewUrl)}
                        note={selectedMap.summary || undefined}
                        metadata={[
                            [
                                'Covered Barangays',
                                selectedMap.barangays.join(', ') || 'Not supplied',
                            ],
                            ['Authority / Reference', selectedMap.authority ?? 'Not supplied'],
                            [
                                'Scale & Projection',
                                selectedMap.scale === selectedMap.crs
                                    ? selectedMap.scale
                                    : `${selectedMap.scale} · ${selectedMap.crs}`,
                            ],
                            ['Map Pin Coordinates', formatCoords(selectedMap)],
                            ['Legend & Notes', selectedMap.legendNotes ?? 'Not supplied'],
                            [
                                'Source Attribution & Last Update',
                                `${selectedMap.sourceAttribution ?? 'Not supplied'} · ${selectedMap.provenanceStatus}${selectedMap.updatedYear ? ` · ${selectedMap.updatedYear}` : ''}`,
                            ],
                        ]}
                    />
                )}

            {/* Open-Licensed Public Reference Plate Dialog */}
            {expandedRefPlate && (
                <MapPlateDialog
                    key={expandedRefPlate.code}
                    open
                    onClose={() => setExpandedRefPlate(null)}
                    title={expandedRefPlate.title}
                    description="Publicly sourced indicative geographic reference plate (read-only). Not an official cadastral survey or legally binding zoning clearance."
                    status="Indicative Reference"
                    category={expandedRefPlate.category}
                    imageUrl={expandedRefPlate.imageUrl}
                    filename={expandedRefPlate.filename}
                    hasPlate={Boolean(expandedRefPlate.imageUrl)}
                    plate={
                        !expandedRefPlate.imageUrl ? (
                            <div className="rounded-lg border border-dashed border-[var(--border-control)] bg-[var(--surface-card)] p-6 text-center text-sm text-[var(--ink-secondary)]">
                                <p className="font-semibold text-[var(--ink-primary)]">
                                    No bundled static image redistributed for this plate.
                                </p>
                                <p className="mt-1.5 text-xs">
                                    {expandedRefPlate.legendNotes}
                                </p>
                                <a
                                    href={expandedRefPlate.sourceUrl}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="municipal-primary-button mt-4 inline-flex"
                                >
                                    Open Official Source Portal
                                </a>
                            </div>
                        ) : undefined
                    }
                    note={expandedRefPlate.description}
                    metadata={[
                        [
                            'Source',
                            <a
                                key="src"
                                href={expandedRefPlate.sourceUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="underline"
                            >
                                {expandedRefPlate.sourceLabel}
                            </a>,
                        ],
                        [
                            'License',
                            <a
                                key="lic"
                                href={expandedRefPlate.licenseUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="underline"
                            >
                                {expandedRefPlate.licenseLabel}
                            </a>,
                        ],
                        ['Coverage', expandedRefPlate.coverage],
                        [
                            'Scale & Projection',
                            expandedRefPlate.scale === expandedRefPlate.crs
                                ? expandedRefPlate.scale
                                : `${expandedRefPlate.scale} · ${expandedRefPlate.crs}`,
                        ],
                        [
                            'Reference Coordinates',
                            `${expandedRefPlate.lat.toFixed(4)}° N, ${expandedRefPlate.lng.toFixed(4)}° E`,
                        ],
                        ['Covered Barangays', expandedRefPlate.barangays.join(', ')],
                        ['Legend & Notes', expandedRefPlate.legendNotes],
                    ]}
                />
            )}

            <MapStudioView
                error={submissionError}
                open={showCreateModal}
                editing={editingMap}
                onClose={() => setShowCreateModal(false)}
                busy={busy}
                values={{
                    code: mapCode,
                    title,
                    category,
                    status,
                    description: summary,
                    imageUrl: '',
                    sourceAttribution: dossier.source_attribution ?? '',
                    barangaysText: barangaysInput,
                    scale,
                    projection: crs,
                    effectivePeriod: dossier.effective_period ?? '',
                    authority: dossier.authority ?? '',
                    legendNotes: dossier.legend_notes ?? '',
                    lat: coordinateInput.lat,
                    lng: coordinateInput.lng,
                }}
                onChange={(field, value) => {
                    if (field === 'lat' || field === 'lng') {
                        setCoordinateInput((coords) => ({
                            ...coords,
                            [field]: String(value),
                        }));
                        if (String(value) !== '')
                            setCoordinates((coords) => ({
                                ...coords,
                                [field]: Number(value),
                            }));
                        return;
                    }
                    const keys: Record<string, string> = {
                        sourceAttribution: 'source_attribution',
                        effectivePeriod: 'effective_period',
                        authority: 'authority',
                        legendNotes: 'legend_notes',
                    };
                    if (keys[field]) {
                        setDossier((d) => ({ ...d, [keys[field]]: String(value) }));
                        return;
                    }
                    const setters: Record<string, (value: string) => void> = {
                        code: setMapCode,
                        title: setTitle,
                        category: setCategory,
                        status: setStatus,
                        description: setSummary,
                        barangaysText: setBarangaysInput,
                        scale: setScale,
                        projection: setCrs,
                    };
                    setters[field]?.(String(value));
                }}
                onSubmit={handleCreateMap}
                categories={Object.fromEntries(
                    categories
                        .filter((cat) => cat !== 'All')
                        .map((cat) => [cat, { label: cat }]),
                )}
                templates={[]}
                barangays={TALIBON_BARANGAYS}
                statuses={[
                    'Draft',
                    'For Review',
                    ...(planningPermissions?.canPublishOrArchive
                        ? ['Published', 'Archived']
                        : []),
                ].map((value) => ({
                    value,
                    label: value,
                    description:
                        value === 'Published'
                            ? 'Visible according to server authorization'
                            : 'Provisional registry record',
                }))}
                onFileUpload={() => {}}
                unavailable={[...(editingMap ? ['code' as const] : []), 'imageUrl']}
                plateAttachmentSection={
                    <div className="space-y-2.5 rounded-xl border border-[var(--border-default)] bg-[var(--surface-recessed)] p-3.5 text-xs">
                        <div className="font-bold uppercase tracking-wide text-[var(--ink-secondary)]">
                            Protected Cartographic Plate Attachment
                        </div>
                        {editingMap ? (
                            <>
                                <label className="block font-semibold text-[var(--ink-primary)]">
                                    Linked private cartographic plate (image or PDF)
                                    <select
                                        className="tcds-input mt-1"
                                        value={dossier.plate_attachment_id ?? ''}
                                        onChange={(e) =>
                                            setDossier((d) => ({
                                                ...d,
                                                plate_attachment_id: e.target.value,
                                            }))
                                        }
                                    >
                                        <option value="">No plate linked</option>
                                        {editingPlateAttachments.map((a) => (
                                            <option key={a.publicId} value={a.attachmentId}>
                                                {a.title} ({a.fileName})
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                {linkedEditingPlate && (
                                    <p className="text-[var(--ink-secondary)]">
                                        Linked file:{' '}
                                        <a
                                            href={linkedEditingPlate.previewUrl}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="font-semibold text-[var(--brand-ink)] underline"
                                        >
                                            {linkedEditingPlate.fileName}
                                        </a>
                                    </p>
                                )}
                                <p className="leading-5 text-[var(--ink-secondary)]">
                                    To attach a new private image or PDF plate, upload it in this record&apos;s{' '}
                                    <strong>Supporting Documents</strong> panel under category{' '}
                                    <strong>Cartographic Plate</strong>, then select it above.
                                </p>
                            </>
                        ) : (
                            <p className="leading-5 text-[var(--ink-secondary)]">
                                Cartographic plates are stored under protected server custody (no unrestricted URLs).{' '}
                                <strong>Step 1:</strong> Save this map record here.{' '}
                                <strong>Step 2:</strong> Upload an image or PDF in the record&apos;s{' '}
                                <strong>Supporting Documents</strong> panel (Category:{' '}
                                <em>Cartographic Plate</em>), then link it via <strong>Edit</strong>.
                            </p>
                        )}
                    </div>
                }
                coordinatePicker={
                    <InteractiveReferenceMap
                        pins={[]}
                        pickMode
                        pickedCoords={
                            coordinateInput.lat !== '' && coordinateInput.lng !== ''
                                ? coordinates
                                : undefined
                        }
                        onPickCoords={(value) => {
                            setCoordinates(value);
                            setCoordinateInput({
                                lat: String(value.lat),
                                lng: String(value.lng),
                            });
                        }}
                        ariaLabel="Click to pick map pin coordinates in Talibon"
                        heightClass="h-52"
                    />
                }
                referenceFields={
                    <div className="grid gap-3 sm:grid-cols-2">
                        <label className="text-xs font-semibold">
                            Verified development plan
                            <select
                                className="tcds-input mt-1"
                                value={dossier.development_plan_id ?? ''}
                                onChange={(e) =>
                                    setDossier((d) => ({
                                        ...d,
                                        development_plan_id: e.target.value,
                                    }))
                                }
                            >
                                <option value="">Not linked</option>
                                {planOptions.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.code}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="text-xs font-semibold">
                            Linked Plan Reference
                            <input
                                required={!dossier.development_plan_id}
                                value={planCode}
                                onChange={(event) => setPlanCode(event.target.value)}
                                className="tcds-input mt-1"
                            />
                        </label>
                        <label className="text-xs font-semibold sm:col-span-2">
                            Coverage Scope
                            <input
                                value={coverage}
                                onChange={(event) => setCoverage(event.target.value)}
                                className="tcds-input mt-1"
                            />
                        </label>
                    </div>
                }
            />
        </AppLayout>
    );
}

import { router, useForm } from '@inertiajs/react';
import {
    Archive,
    ArchiveRestore,
    Building2,
    ChevronRight,
    Download,
    Eye,
    FileText,
    Folder,
    FolderPlus,
    FolderTree,
    Globe2,
    History,
    LayoutGrid,
    List,
    Lock,
    Pencil,
    Plus,
    RotateCcw,
    Search,
    Shield,
    SlidersHorizontal,
    Upload,
    Users,
} from 'lucide-react';
import { type FormEvent, useEffect, useId, useState } from 'react';
import { formatDatePH } from '../../lib/format';
import { Dialog, EmptyState, StatusBadge } from '../ui';
import {
    type ManagedFilesFilters,
    type ManagedFilesWorkspaceData,
    buildManagedQueryParams,
    describeEffectiveAudience,
    formatByteSize,
} from './managedFilesTypes';

type Props = {
    managed: ManagedFilesWorkspaceData;
};

function titleFromFilename(filename: string): string {
    return filename
        .replace(/\.[^.]+$/, '')
        .replace(/[_-]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim()
        .slice(0, 200);
}

export default function ManagedFilesWorkspace({ managed }: Props) {
    const [searchText, setSearchText] = useState(managed.filters.managed_search);
    const [showNewCollection, setShowNewCollection] = useState(false);
    const [showNewFolder, setShowNewFolder] = useState(false);
    const [showUploadDoc, setShowUploadDoc] = useState(false);
    const [showCustodians, setShowCustodians] = useState(false);
    const [editingDocument, setEditingDocument] = useState(false);
    const [moveFolderTarget, setMoveFolderTarget] = useState<{ publicId: string; name: string; parentFolderId: number | null } | null>(null);
    const [renameFolderTarget, setRenameFolderTarget] = useState<{ publicId: string; name: string } | null>(null);
    const [uploadVersionFor, setUploadVersionFor] = useState<string | null>(null);

    const searchId = useId();
    const confFilterId = useId();
    const typeFilterId = useId();
    const classFilterId = useId();

    useEffect(() => {
        setSearchText(managed.filters.managed_search);
    }, [managed.filters.managed_search]);

    const navigate = (overrides: Partial<ManagedFilesFilters>) => {
        const next: ManagedFilesFilters = {
            ...managed.filters,
            ...overrides,
        };
        router.get('/documents', buildManagedQueryParams(next), {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const submitSearch = (event: FormEvent) => {
        event.preventDefault();
        navigate({ managed_search: searchText, managed_document: null });
    };

    const resetFilters = () => {
        setSearchText('');
        navigate({
            managed_search: '',
            managed_confidentiality: '',
            managed_document_type: '',
            managed_classification: '',
            managed_document: null,
        });
    };

    const activeScope: 'department' | 'municipal' =
        managed.selectedCollection?.scopeType ??
        managed.activeScope ??
        (managed.actorDepartment ? 'department' : 'municipal');

    const selectedCollection = managed.selectedCollection;
    const canCreateAnyCollection =
        managed.abilities.can_create_department_collection || managed.abilities.can_create_municipal_collection;
    const canManageCustodians =
        managed.abilities.can_designate_department_custodian || managed.abilities.can_designate_municipal_custodian;

    // Can manage the active workspace either via an existing collection OR via auto-provisioned default scope
    const canManageActiveWorkspace = Boolean(
        managed.enabled &&
            (selectedCollection
                ? selectedCollection.canManage && !selectedCollection.archivedAt
                : activeScope === 'department'
                    ? managed.abilities.can_create_department_collection
                    : managed.abilities.can_create_municipal_collection),
    );
    const canViewArchivedInActive = Boolean(
        selectedCollection
            ? selectedCollection.canViewArchived
            : activeScope === 'department'
                ? managed.abilities.can_create_department_collection
                : managed.abilities.can_create_municipal_collection,
    );

    const officeLabel = managed.actorDepartment?.shortName || managed.actorDepartment?.name || 'My Office';
    const activeOfficeLabel =
        selectedCollection?.departmentCode ||
        selectedCollection?.departmentName ||
        managed.actorDepartment?.code ||
        officeLabel;
    const selectedDocScope = managed.selectedDocument?.collectionScopeType ?? activeScope;
    const selectedDocOfficeLabel =
        managed.selectedDocument?.ownerDepartment?.code ||
        managed.selectedDocument?.ownerDepartment?.name ||
        activeOfficeLabel;
    const selectedDocAudience = managed.selectedDocument
        ? managed.selectedDocument.effectiveAudience ??
          describeEffectiveAudience(selectedDocScope, managed.selectedDocument.confidentiality, selectedDocOfficeLabel)
        : null;
    const departmentCollections = managed.collections.filter((c) => c.scopeType === 'department');
    const municipalCollections = managed.collections.filter((c) => c.scopeType === 'municipal');
    const extraCollections = managed.collections.filter(
        (c) => c.publicId !== managed.defaultCollections?.department && c.publicId !== managed.defaultCollections?.municipal,
    );

    // Forms
    const collectionForm = useForm({
        scope_type: managed.abilities.can_create_department_collection ? 'department' : 'municipal',
        name: '',
        description: '',
        default_confidentiality: 'internal',
    });

    const folderForm = useForm({
        name: '',
        parent_folder_id: managed.selectedFolder ? String(managed.selectedFolder.id) : '',
    });

    const renameForm = useForm({ name: '' });
    const moveFolderForm = useForm({ parent_folder_id: '' });

    const defaultUploadConfidentiality =
        selectedCollection?.defaultConfidentiality ?? (activeScope === 'municipal' ? 'public' : 'internal');

    const uploadDocForm = useForm<{
        title: string;
        description: string;
        folder_id: string;
        document_type_code: string;
        functional_classification_code: string;
        confidentiality: string;
        external_reference: string;
        thematic_tags_input: string;
        change_summary: string;
        file: File | null;
    }>({
        title: '',
        description: '',
        folder_id: managed.selectedFolder ? String(managed.selectedFolder.id) : '',
        document_type_code: '',
        functional_classification_code: '',
        confidentiality: defaultUploadConfidentiality,
        external_reference: '',
        thematic_tags_input: '',
        change_summary: '',
        file: null,
    });

    const editDocForm = useForm({
        title: managed.selectedDocument?.title ?? '',
        description: managed.selectedDocument?.description ?? '',
        document_type_code: managed.selectedDocument?.documentTypeCode ?? '',
        functional_classification_code: managed.selectedDocument?.functionalClassificationCode ?? '',
        confidentiality: managed.selectedDocument?.confidentiality ?? 'internal',
        external_reference: managed.selectedDocument?.externalReference ?? '',
        thematic_tags_input: (managed.selectedDocument?.thematicTags ?? []).join(', '),
    });

    const versionForm = useForm<{ change_summary: string; file: File | null }>({
        change_summary: '',
        file: null,
    });

    const moveDocForm = useForm({
        folder_id: managed.selectedDocument?.folderId ? String(managed.selectedDocument.folderId) : '',
    });

    const custodianForm = useForm({
        scope_type: managed.abilities.can_designate_department_custodian ? 'department' : 'municipal',
        user_id: '',
        notes: '',
    });

    useEffect(() => {
        folderForm.setData('parent_folder_id', managed.selectedFolder ? String(managed.selectedFolder.id) : '');
        uploadDocForm.setData('folder_id', managed.selectedFolder ? String(managed.selectedFolder.id) : '');
    }, [managed.selectedFolder?.id]);

    useEffect(() => {
        uploadDocForm.setData('confidentiality', defaultUploadConfidentiality);
    }, [defaultUploadConfidentiality]);

    useEffect(() => {
        setEditingDocument(false);
        moveDocForm.setData('folder_id', managed.selectedDocument?.folderId ? String(managed.selectedDocument.folderId) : '');
        if (managed.selectedDocument) {
            editDocForm.setData({
                title: managed.selectedDocument.title,
                description: managed.selectedDocument.description ?? '',
                document_type_code: managed.selectedDocument.documentTypeCode ?? '',
                functional_classification_code: managed.selectedDocument.functionalClassificationCode ?? '',
                confidentiality: managed.selectedDocument.confidentiality,
                external_reference: managed.selectedDocument.externalReference ?? '',
                thematic_tags_input: (managed.selectedDocument.thematicTags ?? []).join(', '),
            });
        }
    }, [managed.selectedDocument?.publicId, managed.selectedDocument?.folderId, managed.selectedDocument?.confidentiality]);

    const submitCreateCollection = (event: FormEvent) => {
        event.preventDefault();
        collectionForm.post('/documents/managed/collections', {
            preserveScroll: true,
            onSuccess: () => {
                collectionForm.reset('name', 'description');
                setShowNewCollection(false);
            },
        });
    };

    const submitCreateFolder = (event: FormEvent) => {
        event.preventDefault();
        folderForm.transform((data) => ({
            name: data.name,
            parent_folder_id: selectedCollection && data.parent_folder_id ? Number(data.parent_folder_id) : null,
        }));
        const endpoint = selectedCollection
            ? `/documents/managed/collections/${selectedCollection.publicId}/folders`
            : `/documents/managed/workspaces/${activeScope}/folders`;
        folderForm.post(endpoint, {
            preserveScroll: true,
            onSuccess: () => {
                folderForm.reset('name');
                setShowNewFolder(false);
            },
        });
    };

    const submitRenameFolder = (event: FormEvent) => {
        event.preventDefault();
        if (!renameFolderTarget) return;
        renameForm.put(`/documents/managed/folders/${renameFolderTarget.publicId}`, {
            preserveScroll: true,
            onSuccess: () => setRenameFolderTarget(null),
        });
    };

    const submitMoveFolder = (event: FormEvent) => {
        event.preventDefault();
        if (!moveFolderTarget) return;
        moveFolderForm.transform((data) => ({
            parent_folder_id: data.parent_folder_id ? Number(data.parent_folder_id) : null,
        }));
        moveFolderForm.post(`/documents/managed/folders/${moveFolderTarget.publicId}/move`, {
            preserveScroll: true,
            onSuccess: () => setMoveFolderTarget(null),
        });
    };

    const submitUploadDocument = (event: FormEvent) => {
        event.preventDefault();
        uploadDocForm.transform((data) => ({
            title: data.title,
            description: data.description || null,
            folder_id: selectedCollection && data.folder_id ? Number(data.folder_id) : null,
            document_type_code: data.document_type_code || null,
            functional_classification_code: data.functional_classification_code || null,
            confidentiality: data.confidentiality,
            external_reference: data.external_reference || null,
            thematic_tags: data.thematic_tags_input
                .split(',')
                .map((t) => t.trim())
                .filter(Boolean),
            change_summary: data.change_summary || null,
            file: data.file,
        }));
        const endpoint = selectedCollection
            ? `/documents/managed/collections/${selectedCollection.publicId}/documents`
            : `/documents/managed/workspaces/${activeScope}/documents`;
        uploadDocForm.post(endpoint, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                uploadDocForm.reset('title', 'description', 'external_reference', 'thematic_tags_input', 'change_summary', 'file');
                setShowUploadDoc(false);
            },
        });
    };

    const submitEditDocument = (event: FormEvent) => {
        event.preventDefault();
        if (!managed.selectedDocument) return;
        editDocForm.transform((data) => ({
            title: data.title,
            description: data.description || null,
            document_type_code: data.document_type_code || null,
            functional_classification_code: data.functional_classification_code || null,
            confidentiality: data.confidentiality,
            external_reference: data.external_reference || null,
            thematic_tags: data.thematic_tags_input
                .split(',')
                .map((t) => t.trim())
                .filter(Boolean),
        }));
        editDocForm.put(`/documents/managed/documents/${managed.selectedDocument.publicId}`, {
            preserveScroll: true,
            onSuccess: () => setEditingDocument(false),
        });
    };

    const submitUploadVersion = (event: FormEvent) => {
        event.preventDefault();
        if (!uploadVersionFor) return;
        versionForm.post(`/documents/managed/documents/${uploadVersionFor}/versions`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                versionForm.reset();
                setUploadVersionFor(null);
            },
        });
    };

    const submitMoveDocument = (event: FormEvent) => {
        event.preventDefault();
        if (!managed.selectedDocument) return;
        moveDocForm.transform((data) => ({
            folder_id: data.folder_id ? Number(data.folder_id) : null,
        }));
        moveDocForm.post(`/documents/managed/documents/${managed.selectedDocument.publicId}/move`, {
            preserveScroll: true,
        });
    };

    const submitGrantCustodian = (event: FormEvent) => {
        event.preventDefault();
        custodianForm.transform((data) => ({
            scope_type: data.scope_type,
            user_id: Number(data.user_id),
            notes: data.notes || null,
        }));
        custodianForm.post('/documents/managed/custodians', {
            preserveScroll: true,
            onSuccess: () => custodianForm.reset('user_id', 'notes'),
        });
    };

    const activeCandidates =
        custodianForm.data.scope_type === 'department'
            ? managed.custodianCandidates.department
            : managed.custodianCandidates.municipal;

    const hasActiveFilters = Boolean(
        managed.filters.managed_search ||
            managed.filters.managed_confidentiality ||
            managed.filters.managed_document_type ||
            managed.filters.managed_classification,
    );

    const workspaceTitle =
        selectedCollection?.name ??
        (activeScope === 'department' ? `${officeLabel} Files` : 'Municipal Files');
    const workspaceDescription =
        selectedCollection?.description ??
        (activeScope === 'department'
            ? `Shared files and folders for ${managed.actorDepartment?.name || 'your office'}.`
            : 'Municipal-wide files and references visible to authorized LGU employees.');

    const openScope = (scope: 'department' | 'municipal', includeArchived = false) => {
        const defaultId = scope === 'department' ? managed.defaultCollections?.department : managed.defaultCollections?.municipal;
        navigate({
            managed_scope: scope,
            collection: defaultId ?? null,
            folder: null,
            managed_document: null,
            include_archived: includeArchived,
        });
    };

    const isMyOfficeActive =
        activeScope === 'department' &&
        !managed.filters.include_archived &&
        (!selectedCollection || selectedCollection.publicId === managed.defaultCollections?.department);
    const isMunicipalActive =
        activeScope === 'municipal' &&
        !managed.filters.include_archived &&
        (!selectedCollection || selectedCollection.publicId === managed.defaultCollections?.municipal);

    return (
        <div className="space-y-4">
            {!managed.enabled && (
                <div
                    role="status"
                    className="tcds-card flex items-start gap-3 border-amber-300 bg-amber-50/70 p-3 text-sm text-amber-950"
                >
                    <Lock size={18} aria-hidden="true" className="mt-0.5 shrink-0" />
                    <div>
                        <p className="font-bold">Institutional DMS is currently in read-only mode</p>
                        <p className="text-xs">
                            All stored files, folders, immutable versions, and audit history remain preserved and downloadable for authorized personnel.
                        </p>
                    </div>
                </div>
            )}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-[260px_minmax(0,1fr)]">
                {/* Shared-Drive Navigation Sidebar */}
                <aside aria-label="Shared file workspaces" className="tcds-card flex flex-col gap-3 p-3.5">
                    <div className="flex items-center justify-between gap-2">
                        <h2 className="flex items-center gap-1.5 text-sm font-bold text-[var(--ink-primary)]">
                            <FolderTree size={16} aria-hidden="true" />
                            <span>File Drives</span>
                        </h2>
                        {canManageCustodians && (
                            <button
                                type="button"
                                onClick={() => setShowCustodians(true)}
                                className="inline-flex min-h-9 items-center gap-1 rounded-md border border-[var(--border-default)] px-2.5 text-xs font-semibold text-[var(--ink-secondary)] hover:bg-[var(--surface-hover)] hover:text-[var(--ink-primary)]"
                                title="Designate office or municipal document managers"
                            >
                                <Users size={14} aria-hidden="true" />
                                <span>Managers</span>
                            </button>
                        )}
                    </div>

                    <nav aria-label="Primary file drives" className="space-y-1">
                        {managed.actorDepartment && (
                            <button
                                type="button"
                                aria-current={isMyOfficeActive ? 'page' : undefined}
                                onClick={() => openScope('department', false)}
                                className={`flex w-full items-center justify-between gap-2 rounded-lg border px-3 py-2.5 text-left text-sm font-semibold transition-colors ${
                                    isMyOfficeActive
                                        ? 'border-[var(--brand-primary)] bg-[var(--brand-soft)] text-[var(--brand-ink)]'
                                        : 'border-transparent text-[var(--ink-primary)] hover:bg-[var(--surface-hover)]'
                                }`}
                            >
                                <span className="flex min-w-0 items-center gap-2">
                                    <Building2 size={16} aria-hidden="true" className="shrink-0" />
                                    <span className="truncate">My Office</span>
                                </span>
                                <span className="shrink-0 text-[11px] font-medium text-[var(--ink-secondary)]">
                                    {managed.actorDepartment.code}
                                </span>
                            </button>
                        )}

                        <button
                            type="button"
                            aria-current={isMunicipalActive ? 'page' : undefined}
                            onClick={() => openScope('municipal', false)}
                            className={`flex w-full items-center justify-between gap-2 rounded-lg border px-3 py-2.5 text-left text-sm font-semibold transition-colors ${
                                isMunicipalActive
                                    ? 'border-[var(--brand-primary)] bg-[var(--brand-soft)] text-[var(--brand-ink)]'
                                    : 'border-transparent text-[var(--ink-primary)] hover:bg-[var(--surface-hover)]'
                            }`}
                        >
                            <span className="flex min-w-0 items-center gap-2">
                                <Globe2 size={16} aria-hidden="true" className="shrink-0" />
                                <span className="truncate">Municipal Files</span>
                            </span>
                            <span className="shrink-0 text-[11px] font-medium text-[var(--ink-secondary)]">
                                Shared
                            </span>
                        </button>

                        {canViewArchivedInActive && selectedCollection && (
                            <button
                                type="button"
                                aria-current={managed.filters.include_archived ? 'page' : undefined}
                                onClick={() =>
                                    navigate({
                                        include_archived: !managed.filters.include_archived,
                                        managed_document: null,
                                    })
                                }
                                className={`flex w-full items-center justify-between gap-2 rounded-lg border px-3 py-2.5 text-left text-sm font-semibold transition-colors ${
                                    managed.filters.include_archived
                                        ? 'border-amber-600 bg-amber-50 text-amber-950 dark:bg-amber-950/30 dark:text-amber-200'
                                        : 'border-transparent text-[var(--ink-secondary)] hover:bg-[var(--surface-hover)] hover:text-[var(--ink-primary)]'
                                }`}
                            >
                                <span className="flex min-w-0 items-center gap-2">
                                    <Archive size={16} aria-hidden="true" className="shrink-0" />
                                    <span className="truncate">Archive</span>
                                </span>
                                <span className="shrink-0 text-[11px] font-medium">
                                    {managed.filters.include_archived ? 'Shown' : 'Hidden'}
                                </span>
                            </button>
                        )}
                    </nav>

                    {/* Additional collections / workspaces kept unobtrusive */}
                    {(extraCollections.length > 0 || canCreateAnyCollection) && (
                        <details
                            open={extraCollections.some((c) => c.publicId === selectedCollection?.publicId)}
                            className="border-t border-[var(--border-default)] pt-3"
                        >
                            <summary className="flex cursor-pointer items-center justify-between text-xs font-bold uppercase tracking-wide text-[var(--ink-secondary)]">
                                <span>Additional Workspaces ({extraCollections.length})</span>
                            </summary>
                            <div className="mt-2 space-y-1.5">
                                {extraCollections.map((col) => {
                                    const isActive = selectedCollection?.publicId === col.publicId;
                                    return (
                                        <button
                                            key={col.publicId}
                                            type="button"
                                            aria-current={isActive ? 'true' : undefined}
                                            onClick={() =>
                                                navigate({
                                                    managed_scope: col.scopeType,
                                                    collection: col.publicId,
                                                    folder: null,
                                                    managed_document: null,
                                                })
                                            }
                                            className={`flex w-full items-center justify-between gap-2 rounded-lg border px-2.5 py-2 text-left text-xs font-semibold transition-colors ${
                                                isActive
                                                    ? 'border-[var(--brand-primary)] bg-[var(--brand-soft)] text-[var(--brand-ink)]'
                                                    : 'border-transparent text-[var(--ink-primary)] hover:bg-[var(--surface-hover)]'
                                            }`}
                                        >
                                            <span className="truncate">{col.name}</span>
                                            <StatusBadge tone={col.scopeType === 'municipal' ? 'info' : 'neutral'}>
                                                {col.scopeType === 'municipal' ? 'Municipal' : col.departmentCode ?? 'Office'}
                                            </StatusBadge>
                                        </button>
                                    );
                                })}
                                {canCreateAnyCollection && (
                                    <button
                                        type="button"
                                        onClick={() => setShowNewCollection(true)}
                                        className="mt-1 inline-flex min-h-9 w-full items-center justify-center gap-1.5 rounded-lg border border-dashed border-[var(--border-control)] px-2.5 text-xs font-semibold text-[var(--ink-secondary)] hover:border-[var(--brand-primary)] hover:text-[var(--brand-ink)]"
                                    >
                                        <Plus size={14} aria-hidden="true" />
                                        <span>New Workspace</span>
                                    </button>
                                )}
                            </div>
                        </details>
                    )}

                    {/* Quick context hint */}
                    <div className="mt-auto rounded-lg bg-[var(--surface-recessed)] p-2.5 text-[11px] leading-relaxed text-[var(--ink-secondary)]">
                        {activeScope === 'department' ? (
                            <>
                                <strong>My Office</strong> files stay private to {officeLabel} (both General and Internal). Only office heads and designated managers can upload, organize, or view Restricted/Confidential items.
                            </>
                        ) : (
                            <>
                                <strong>Municipal Files</strong> marked Public or Internal are visible to all active municipal employees across offices. Restricted and Confidential files stay limited to designated municipal managers.
                            </>
                        )}
                    </div>
                </aside>

                {/* Main Shared-Drive Workspace */}
                <section aria-label="Managed files workspace" className="min-w-0 space-y-4">
                    {/* Workspace Header & Breadcrumbs */}
                    <div className="tcds-card space-y-3 p-4">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="min-w-0">
                                <div className="flex flex-wrap items-center gap-2">
                                    <h2 className="text-base font-extrabold text-[var(--ink-primary)]">
                                        {workspaceTitle}
                                    </h2>
                                    <StatusBadge tone={activeScope === 'municipal' ? 'info' : 'neutral'}>
                                        {activeScope === 'municipal' ? 'Municipal Shared Drive' : `${officeLabel} Drive`}
                                    </StatusBadge>
                                    {selectedCollection?.archivedAt && (
                                        <StatusBadge tone="warn">Archived</StatusBadge>
                                    )}
                                    {managed.filters.include_archived && (
                                        <StatusBadge tone="warn">Showing Archived</StatusBadge>
                                    )}
                                </div>
                                <p className="mt-0.5 text-xs text-[var(--ink-secondary)]">{workspaceDescription}</p>
                            </div>

                            <div className="flex flex-wrap items-center gap-2">
                                {canManageActiveWorkspace && (
                                    <>
                                        <button
                                            type="button"
                                            onClick={() => setShowUploadDoc(true)}
                                            className="municipal-primary-button"
                                        >
                                            <Upload size={15} aria-hidden="true" />
                                            <span>Upload File</span>
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setShowNewFolder(true)}
                                            className="municipal-secondary-button"
                                        >
                                            <FolderPlus size={15} aria-hidden="true" />
                                            <span>New Folder</span>
                                        </button>
                                    </>
                                )}
                                {selectedCollection?.canManage && managed.enabled && selectedCollection.archivedAt && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            router.post(
                                                `/documents/managed/collections/${selectedCollection.publicId}/restore`,
                                                {},
                                                { preserveScroll: true },
                                            )
                                        }
                                        className="municipal-primary-button"
                                    >
                                        <ArchiveRestore size={15} aria-hidden="true" />
                                        <span>Restore Workspace</span>
                                    </button>
                                )}
                            </div>
                        </div>

                        {/* Folder Breadcrumb */}
                        <nav aria-label="Folder breadcrumb" className="flex flex-wrap items-center gap-1 border-t border-[var(--border-default)] pt-2.5 text-xs">
                            <button
                                type="button"
                                onClick={() => navigate({ folder: null, managed_document: null })}
                                className={`rounded px-1.5 py-0.5 font-semibold hover:underline ${
                                    !managed.selectedFolder ? 'text-[var(--ink-primary)]' : 'text-[var(--brand-ink)]'
                                }`}
                            >
                                {workspaceTitle}
                            </button>
                            {managed.breadcrumbs.map((crumb) => (
                                <span key={crumb.publicId} className="inline-flex items-center gap-1">
                                    <ChevronRight size={13} aria-hidden="true" className="text-[var(--ink-tertiary)]" />
                                    <button
                                        type="button"
                                        onClick={() => navigate({ folder: crumb.publicId, managed_document: null })}
                                        className={`rounded px-1.5 py-0.5 font-semibold hover:underline ${
                                            managed.selectedFolder?.publicId === crumb.publicId
                                                ? 'text-[var(--ink-primary)]'
                                                : 'text-[var(--brand-ink)]'
                                        }`}
                                    >
                                        {crumb.name}
                                    </button>
                                </span>
                            ))}
                        </nav>
                    </div>

                    {/* Search, Progressive Filters & View Toggle */}
                    {selectedCollection && (
                        <div className="tcds-card space-y-2.5 p-3">
                            <form onSubmit={submitSearch} className="flex flex-wrap items-center gap-2">
                                <div className="min-w-[14rem] flex-1">
                                    <label htmlFor={searchId} className="sr-only">Search files by title, tag, or reference</label>
                                    <div className="relative">
                                        <Search size={15} aria-hidden="true" className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--ink-secondary)]" />
                                        <input
                                            id={searchId}
                                            type="search"
                                            value={searchText}
                                            onChange={(e) => setSearchText(e.target.value)}
                                            placeholder="Search files by title, tag, or reference…"
                                            className="tcds-input pl-9"
                                        />
                                    </div>
                                </div>
                                <button type="submit" className="municipal-primary-button">Search</button>
                                {hasActiveFilters && (
                                    <button type="button" onClick={resetFilters} className="municipal-secondary-button">
                                        <RotateCcw size={14} aria-hidden="true" />
                                        <span>Clear</span>
                                    </button>
                                )}
                                <div className="ml-auto inline-flex rounded-lg border border-[var(--border-default)] bg-[var(--surface-recessed)] p-0.5">
                                    <button
                                        type="button"
                                        aria-label="List view"
                                        aria-pressed={managed.filters.managed_view === 'list'}
                                        onClick={() => navigate({ managed_view: 'list' })}
                                        className={`inline-flex min-h-9 items-center gap-1 rounded-md px-2.5 text-xs font-semibold ${
                                            managed.filters.managed_view === 'list'
                                                ? 'bg-[var(--brand-primary)] text-white'
                                                : 'text-[var(--ink-secondary)] hover:text-[var(--ink-primary)]'
                                        }`}
                                    >
                                        <List size={14} aria-hidden="true" />
                                        <span className="hidden sm:inline">List</span>
                                    </button>
                                    <button
                                        type="button"
                                        aria-label="Grid view"
                                        aria-pressed={managed.filters.managed_view === 'grid'}
                                        onClick={() => navigate({ managed_view: 'grid' })}
                                        className={`inline-flex min-h-9 items-center gap-1 rounded-md px-2.5 text-xs font-semibold ${
                                            managed.filters.managed_view === 'grid'
                                                ? 'bg-[var(--brand-primary)] text-white'
                                                : 'text-[var(--ink-secondary)] hover:text-[var(--ink-primary)]'
                                        }`}
                                    >
                                        <LayoutGrid size={14} aria-hidden="true" />
                                        <span className="hidden sm:inline">Grid</span>
                                    </button>
                                </div>
                            </form>

                            <details open={Boolean(managed.filters.managed_confidentiality || managed.filters.managed_document_type || managed.filters.managed_classification)}>
                                <summary className="inline-flex cursor-pointer items-center gap-1.5 text-xs font-semibold text-[var(--ink-secondary)] hover:text-[var(--ink-primary)]">
                                    <SlidersHorizontal size={13} aria-hidden="true" />
                                    <span>Filter by access level or classification</span>
                                </summary>
                                <div className="mt-2.5 grid grid-cols-1 gap-2.5 border-t border-[var(--border-default)] pt-2.5 sm:grid-cols-3">
                                    <div>
                                        <label htmlFor={confFilterId} className="block text-[11px] font-semibold text-[var(--ink-secondary)]">
                                            Access Level
                                        </label>
                                        <select
                                            id={confFilterId}
                                            value={managed.filters.managed_confidentiality}
                                            onChange={(e) => navigate({ managed_confidentiality: e.target.value, managed_document: null })}
                                            className="tcds-input mt-1"
                                        >
                                            <option value="">All access levels</option>
                                            {managed.vocabularies.confidentialities.map((c) => (
                                                <option key={c} value={c}>
                                                    {describeEffectiveAudience(activeScope, c, activeOfficeLabel).badgeLabel}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div>
                                        <label htmlFor={typeFilterId} className="block text-[11px] font-semibold text-[var(--ink-secondary)]">
                                            Document Type
                                        </label>
                                        <select
                                            id={typeFilterId}
                                            value={managed.filters.managed_document_type}
                                            onChange={(e) => navigate({ managed_document_type: e.target.value, managed_document: null })}
                                            className="tcds-input mt-1"
                                        >
                                            <option value="">All document types</option>
                                            {Object.entries(managed.vocabularies.documentTypes).map(([code, label]) => (
                                                <option key={code} value={code}>{label}</option>
                                            ))}
                                        </select>
                                    </div>
                                    <div>
                                        <label htmlFor={classFilterId} className="block text-[11px] font-semibold text-[var(--ink-secondary)]">
                                            Classification
                                        </label>
                                        <select
                                            id={classFilterId}
                                            value={managed.filters.managed_classification}
                                            onChange={(e) => navigate({ managed_classification: e.target.value, managed_document: null })}
                                            className="tcds-input mt-1"
                                        >
                                            <option value="">All classifications</option>
                                            {Object.entries(managed.vocabularies.functionalClassifications).map(([code, label]) => (
                                                <option key={code} value={code}>{label}</option>
                                            ))}
                                        </select>
                                    </div>
                                </div>
                            </details>
                        </div>
                    )}

                    {/* Folders Section */}
                    {managed.folders.length > 0 && (
                        <div className="space-y-2">
                            <h3 className="px-1 text-xs font-bold uppercase tracking-wider text-[var(--ink-secondary)]">
                                Folders ({managed.folders.length})
                            </h3>
                            <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2 xl:grid-cols-3">
                                {managed.folders.map((folder) => (
                                    <div
                                        key={folder.publicId}
                                        className="tcds-card flex items-center justify-between gap-2 p-3 transition-colors hover:border-[var(--brand-primary)]"
                                    >
                                        <button
                                            type="button"
                                            onClick={() => navigate({ folder: folder.publicId, managed_document: null })}
                                            className="flex min-w-0 flex-1 items-center gap-2.5 text-left"
                                        >
                                            <Folder size={20} aria-hidden="true" className="shrink-0 text-[var(--brand-ink)]" />
                                            <div className="min-w-0">
                                                <div className="truncate text-sm font-semibold text-[var(--ink-primary)]">{folder.name}</div>
                                                {folder.archivedAt && (
                                                    <span className="text-[11px] font-semibold text-amber-700">Archived</span>
                                                )}
                                            </div>
                                        </button>

                                        {canManageActiveWorkspace && (
                                            <div className="flex shrink-0 items-center gap-1">
                                                {!folder.archivedAt ? (
                                                    <>
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                renameForm.setData('name', folder.name);
                                                                setRenameFolderTarget({ publicId: folder.publicId, name: folder.name });
                                                            }}
                                                            className="rounded px-2 py-1 text-xs font-semibold text-[var(--ink-secondary)] hover:bg-[var(--surface-hover)] hover:text-[var(--ink-primary)]"
                                                        >
                                                            Rename
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                moveFolderForm.setData('parent_folder_id', folder.parentFolderId ? String(folder.parentFolderId) : '');
                                                                setMoveFolderTarget({
                                                                    publicId: folder.publicId,
                                                                    name: folder.name,
                                                                    parentFolderId: folder.parentFolderId,
                                                                });
                                                            }}
                                                            className="rounded px-2 py-1 text-xs font-semibold text-[var(--ink-secondary)] hover:bg-[var(--surface-hover)] hover:text-[var(--ink-primary)]"
                                                        >
                                                            Move
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                router.post(
                                                                    `/documents/managed/folders/${folder.publicId}/archive`,
                                                                    {},
                                                                    { preserveScroll: true },
                                                                )
                                                            }
                                                            className="rounded px-2 py-1 text-xs font-semibold text-amber-700 hover:bg-amber-50"
                                                        >
                                                            Archive
                                                        </button>
                                                    </>
                                                ) : (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            router.post(
                                                                `/documents/managed/folders/${folder.publicId}/restore`,
                                                                {},
                                                                { preserveScroll: true },
                                                            )
                                                        }
                                                        className="rounded px-2 py-1 text-xs font-semibold text-[var(--brand-ink)] hover:bg-[var(--brand-soft)]"
                                                    >
                                                        Restore
                                                    </button>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* Files List / Grid / Empty State */}
                    {managed.documents.length === 0 ? (
                        managed.folders.length === 0 || hasActiveFilters ? (
                            <EmptyState
                                icon={<FileText size={26} aria-hidden="true" />}
                                title={hasActiveFilters ? 'No matching files found' : `No files in ${managed.selectedFolder ? managed.selectedFolder.name : workspaceTitle} yet`}
                                description={
                                    hasActiveFilters
                                        ? 'Try a different search keyword or clear your active filters.'
                                        : canManageActiveWorkspace
                                            ? 'Upload a PDF, Word document, or image, or create folders to organize files for your team.'
                                            : activeScope === 'department'
                                                ? `Your office head or a designated ${officeLabel} document manager can upload files here.`
                                                : 'Designated municipal document managers can upload shared files here.'
                                }
                                action={
                                    hasActiveFilters ? (
                                        <button type="button" onClick={resetFilters} className="municipal-secondary-button">
                                            Clear filters
                                        </button>
                                    ) : canManageActiveWorkspace ? (
                                        <div className="flex flex-wrap justify-center gap-2">
                                            <button type="button" onClick={() => setShowUploadDoc(true)} className="municipal-primary-button">
                                                <Upload size={15} aria-hidden="true" />
                                                <span>Upload First File</span>
                                            </button>
                                            <button type="button" onClick={() => setShowNewFolder(true)} className="municipal-secondary-button">
                                                <FolderPlus size={15} aria-hidden="true" />
                                                <span>Create Folder</span>
                                            </button>
                                        </div>
                                    ) : undefined
                                }
                            />
                        ) : null
                    ) : managed.filters.managed_view === 'grid' ? (
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                            {managed.documents.map((doc) => (
                                <article key={doc.publicId} className="tcds-card flex flex-col justify-between gap-3 p-4">
                                    <div className="space-y-1.5">
                                        <div className="flex items-start justify-between gap-2">
                                            <button
                                                type="button"
                                                onClick={() => navigate({ managed_document: doc.publicId })}
                                                className="text-left text-sm font-bold text-[var(--ink-primary)] hover:text-[var(--brand-ink)] hover:underline"
                                            >
                                                {doc.title}
                                            </button>
                                            <StatusBadge tone="neutral">v{doc.currentVersionNumber}</StatusBadge>
                                        </div>
                                        <p className="truncate text-xs text-[var(--ink-secondary)]">
                                            {doc.currentVersion?.originalName ?? 'No file'}
                                            {doc.currentVersion ? ` · ${formatByteSize(doc.currentVersion.sizeBytes)}` : ''}
                                        </p>
                                        <div className="flex flex-wrap gap-1.5 pt-1">
                                            {(() => {
                                                const audience =
                                                    doc.effectiveAudience ??
                                                    describeEffectiveAudience(
                                                        doc.collectionScopeType ?? activeScope,
                                                        doc.confidentiality,
                                                        doc.ownerDepartment?.code || doc.ownerDepartment?.name || activeOfficeLabel,
                                                    );
                                                return (
                                                    <span title={audience.explanation}>
                                                        <StatusBadge tone={audience.managersOnly ? 'warn' : 'info'}>
                                                            {audience.badgeLabel}
                                                        </StatusBadge>
                                                    </span>
                                                );
                                            })()}
                                            {doc.archivedAt && <StatusBadge tone="warn">Archived</StatusBadge>}
                                        </div>
                                    </div>
                                    <div className="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--border-default)] pt-2.5 text-xs">
                                        <button
                                            type="button"
                                            onClick={() => navigate({ managed_document: doc.publicId })}
                                            className="font-semibold text-[var(--brand-ink)] hover:underline"
                                        >
                                            Details &amp; Versions
                                        </button>
                                        <div className="flex items-center gap-1.5">
                                            {doc.currentVersion?.previewUrl && (
                                                <a
                                                    href={doc.currentVersion.previewUrl}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="inline-flex min-h-8 items-center gap-1 rounded-md border border-[var(--border-default)] px-2 py-1 font-semibold text-[var(--ink-primary)] hover:bg-[var(--surface-hover)]"
                                                >
                                                    <Eye size={13} aria-hidden="true" />
                                                    <span>Preview</span>
                                                </a>
                                            )}
                                            {doc.currentVersion && (
                                                <a
                                                    href={doc.currentVersion.downloadUrl}
                                                    className="inline-flex min-h-8 items-center gap-1 rounded-md border border-[var(--border-default)] px-2 py-1 font-semibold text-[var(--brand-ink)] hover:bg-[var(--surface-hover)]"
                                                >
                                                    <Download size={13} aria-hidden="true" />
                                                    <span>Download</span>
                                                </a>
                                            )}
                                        </div>
                                    </div>
                                </article>
                            ))}
                        </div>
                    ) : (
                        <div tabIndex={0} role="region" aria-label="Files list" className="tcds-table-region">
                            <table className="tcds-table" data-stack-mobile="true">
                                <thead>
                                    <tr>
                                        <th scope="col" className="!px-3">File Name &amp; Title</th>
                                        <th scope="col" className="!px-3">Access</th>
                                        <th scope="col" className="!px-3">Version</th>
                                        <th scope="col" className="!px-3">Updated</th>
                                        <th scope="col" className="!px-3 text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {managed.documents.map((doc) => (
                                        <tr key={doc.publicId}>
                                            <th scope="row" className="max-w-md !px-3 font-normal">
                                                <button
                                                    type="button"
                                                    onClick={() => navigate({ managed_document: doc.publicId })}
                                                    className="text-left text-sm font-semibold text-[var(--ink-primary)] hover:text-[var(--brand-ink)] hover:underline"
                                                >
                                                    {doc.title}
                                                </button>
                                                <div className="mt-0.5 truncate text-xs text-[var(--ink-secondary)]">
                                                    {doc.currentVersion?.originalName ?? '—'}
                                                    {doc.currentVersion ? ` · ${formatByteSize(doc.currentVersion.sizeBytes)}` : ''}
                                                    {doc.folderName ? ` · Folder: ${doc.folderName}` : ''}
                                                </div>
                                            </th>
                                            <td data-label="Access" className="!px-3">
                                                <div className="flex flex-wrap gap-1">
                                                    {(() => {
                                                        const audience =
                                                            doc.effectiveAudience ??
                                                            describeEffectiveAudience(
                                                                doc.collectionScopeType ?? activeScope,
                                                                doc.confidentiality,
                                                                doc.ownerDepartment?.code || doc.ownerDepartment?.name || activeOfficeLabel,
                                                            );
                                                        return (
                                                            <span title={audience.explanation}>
                                                                <StatusBadge tone={audience.managersOnly ? 'warn' : 'info'}>
                                                                    {audience.badgeLabel}
                                                                </StatusBadge>
                                                            </span>
                                                        );
                                                    })()}
                                                    {doc.archivedAt && <StatusBadge tone="warn">Archived</StatusBadge>}
                                                </div>
                                            </td>
                                            <td data-label="Version" className="!px-3 whitespace-nowrap text-xs font-semibold text-[var(--ink-secondary)]">
                                                v{doc.currentVersionNumber}
                                            </td>
                                            <td data-label="Updated" className="!px-3 whitespace-nowrap text-xs text-[var(--ink-secondary)]">
                                                {doc.updatedAt ? formatDatePH(doc.updatedAt) : '—'}
                                            </td>
                                            <td data-label="Actions" className="!px-3 text-right">
                                                <div className="inline-flex flex-wrap items-center justify-end gap-1.5">
                                                    {doc.currentVersion?.previewUrl && (
                                                        <a
                                                            href={doc.currentVersion.previewUrl}
                                                            target="_blank"
                                                            rel="noopener noreferrer"
                                                            className="inline-flex min-h-9 items-center gap-1 rounded-lg border border-[var(--border-control)] bg-[var(--surface-card)] px-2.5 text-xs font-semibold text-[var(--ink-primary)] hover:border-[var(--brand-primary)] hover:bg-[var(--brand-soft)]"
                                                        >
                                                            <Eye size={13} aria-hidden="true" />
                                                            <span>Preview</span>
                                                        </a>
                                                    )}
                                                    {doc.currentVersion && (
                                                        <a
                                                            href={doc.currentVersion.downloadUrl}
                                                            className="inline-flex min-h-9 items-center gap-1 rounded-lg border border-[var(--border-control)] bg-[var(--surface-card)] px-2.5 text-xs font-semibold text-[var(--brand-ink)] hover:border-[var(--brand-primary)] hover:bg-[var(--brand-soft)]"
                                                        >
                                                            <Download size={13} aria-hidden="true" />
                                                            <span>Download</span>
                                                        </a>
                                                    )}
                                                    <button
                                                        type="button"
                                                        onClick={() => navigate({ managed_document: doc.publicId })}
                                                        className="inline-flex min-h-9 items-center gap-1 rounded-lg border border-[var(--border-control)] bg-[var(--surface-card)] px-2.5 text-xs font-semibold text-[var(--ink-primary)] hover:border-[var(--brand-primary)] hover:bg-[var(--brand-soft)]"
                                                    >
                                                        <span>Details</span>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            </div>

            {/* Document Details, Metadata Editing, Immutable Versions & Audit History Drawer */}
            <Dialog
                open={Boolean(managed.selectedDocument)}
                onClose={() => navigate({ managed_document: null })}
                variant="drawer-right"
                title={managed.selectedDocument?.title ?? 'Document Details'}
                description="Preview, download, manage versions, and review file history."
            >
                {managed.selectedDocument && (
                    <div className="space-y-4 text-sm">
                        <div className="flex flex-wrap items-center gap-2">
                            <StatusBadge tone="neutral">v{managed.selectedDocument.currentVersionNumber}</StatusBadge>
                            {selectedDocAudience && (
                                <StatusBadge tone={selectedDocAudience.managersOnly ? 'warn' : 'info'}>
                                    {selectedDocAudience.badgeLabel}
                                </StatusBadge>
                            )}
                            {managed.selectedDocument.archivedAt && <StatusBadge tone="warn">Archived</StatusBadge>}
                        </div>

                        {selectedDocAudience && (
                            <div
                                data-document-effective-audience="true"
                                className="rounded-lg border border-[var(--border-subtle)] bg-[var(--surface-recessed)] px-3 py-2 text-xs leading-relaxed text-[var(--ink-secondary)]"
                            >
                                <span className="font-semibold text-[var(--ink-primary)]">Who can access this file: </span>
                                {selectedDocAudience.explanation}
                            </div>
                        )}

                        {/* Quick Preview & Download bar */}
                        {managed.selectedDocument.versions[0] && (
                            <div className="flex flex-wrap gap-2">
                                {managed.selectedDocument.versions[0].previewUrl && (
                                    <a
                                        href={managed.selectedDocument.versions[0].previewUrl}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="municipal-primary-button"
                                    >
                                        <Eye size={15} aria-hidden="true" />
                                        <span>Open Preview</span>
                                    </a>
                                )}
                                <a
                                    href={managed.selectedDocument.versions[0].downloadUrl}
                                    className="municipal-secondary-button"
                                >
                                    <Download size={15} aria-hidden="true" />
                                    <span>Download Latest (v{managed.selectedDocument.versions[0].versionNumber})</span>
                                </a>
                            </div>
                        )}

                        <dl className="grid grid-cols-1 gap-2 rounded-lg border border-[var(--border-subtle)] bg-[var(--surface-recessed)] p-3 text-xs sm:grid-cols-2">
                            <div>
                                <dt className="font-semibold text-[var(--ink-secondary)]">Owner</dt>
                                <dd className="mt-0.5 font-medium text-[var(--ink-primary)]">
                                    {managed.selectedDocument.ownerDepartment
                                        ? `${managed.selectedDocument.ownerDepartment.name} (${managed.selectedDocument.ownerDepartment.code ?? 'Office'})`
                                        : 'Municipal Shared Drive'}
                                </dd>
                            </div>
                            <div>
                                <dt className="font-semibold text-[var(--ink-secondary)]">Folder</dt>
                                <dd className="mt-0.5 text-[var(--ink-primary)]">
                                    {managed.selectedDocument.folderName || 'Drive Root'}
                                </dd>
                            </div>
                            <div>
                                <dt className="font-semibold text-[var(--ink-secondary)]">Uploaded By</dt>
                                <dd className="mt-0.5 text-[var(--ink-primary)]">
                                    {managed.selectedDocument.createdByName || 'Unknown'}
                                </dd>
                            </div>
                            {managed.selectedDocument.externalReference && (
                                <div>
                                    <dt className="font-semibold text-[var(--ink-secondary)]">Reference No.</dt>
                                    <dd className="mt-0.5 font-mono text-[var(--ink-primary)]">
                                        {managed.selectedDocument.externalReference}
                                    </dd>
                                </div>
                            )}
                        </dl>

                        {managed.selectedDocument.description && !editingDocument && (
                            <p className="text-xs leading-relaxed text-[var(--ink-secondary)]">
                                {managed.selectedDocument.description}
                            </p>
                        )}

                        {managed.selectedDocument.thematicTags.length > 0 && !editingDocument && (
                            <div className="flex flex-wrap gap-1.5">
                                {managed.selectedDocument.thematicTags.map((tag) => (
                                    <span
                                        key={tag}
                                        className="rounded-full bg-[var(--surface-recessed)] px-2.5 py-0.5 text-xs font-medium text-[var(--ink-secondary)]"
                                    >
                                        #{tag}
                                    </span>
                                ))}
                            </div>
                        )}

                        {/* Manager Actions */}
                        {selectedCollection?.canManage && managed.enabled && (
                            <div className="space-y-3 rounded-lg border border-[var(--border-default)] p-3">
                                {!managed.selectedDocument.archivedAt ? (
                                    <>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <button
                                                type="button"
                                                onClick={() => setUploadVersionFor(managed.selectedDocument!.publicId)}
                                                className="municipal-primary-button"
                                            >
                                                <Upload size={14} aria-hidden="true" />
                                                <span>Upload New Version</span>
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setEditingDocument((prev) => !prev)}
                                                className="municipal-secondary-button"
                                            >
                                                <Pencil size={14} aria-hidden="true" />
                                                <span>{editingDocument ? 'Close Editor' : 'Edit Details'}</span>
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    router.post(
                                                        `/documents/managed/documents/${managed.selectedDocument!.publicId}/archive`,
                                                        {},
                                                        { preserveScroll: true },
                                                    )
                                                }
                                                className="municipal-secondary-button"
                                            >
                                                <Archive size={14} aria-hidden="true" />
                                                <span>Archive Document</span>
                                            </button>
                                        </div>

                                        {editingDocument && (
                                            <form onSubmit={submitEditDocument} className="space-y-2.5 border-t border-[var(--border-default)] pt-3 text-xs">
                                                <label className="block font-semibold text-[var(--ink-secondary)]">
                                                    Title
                                                    <input
                                                        type="text"
                                                        required
                                                        maxLength={200}
                                                        value={editDocForm.data.title}
                                                        onChange={(e) => editDocForm.setData('title', e.target.value)}
                                                        className="tcds-input mt-1"
                                                    />
                                                </label>
                                                <label className="block font-semibold text-[var(--ink-secondary)]">
                                                    Description (Optional)
                                                    <textarea
                                                        rows={2}
                                                        maxLength={2000}
                                                        value={editDocForm.data.description}
                                                        onChange={(e) => editDocForm.setData('description', e.target.value)}
                                                        className="tcds-input mt-1"
                                                    />
                                                </label>
                                                <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                                                    <label className="block font-semibold text-[var(--ink-secondary)]">
                                                        Access Level (Effective Audience)
                                                        <select
                                                            value={editDocForm.data.confidentiality}
                                                            onChange={(e) => editDocForm.setData('confidentiality', e.target.value)}
                                                            className="tcds-input mt-1"
                                                        >
                                                            {managed.vocabularies.confidentialities.map((c) => (
                                                                <option key={c} value={c}>
                                                                    {describeEffectiveAudience(selectedDocScope, c, selectedDocOfficeLabel).label}
                                                                </option>
                                                            ))}
                                                        </select>
                                                    </label>
                                                    <label className="block font-semibold text-[var(--ink-secondary)]">
                                                        Reference No. (Optional)
                                                        <input
                                                            type="text"
                                                            maxLength={120}
                                                            value={editDocForm.data.external_reference}
                                                            onChange={(e) => editDocForm.setData('external_reference', e.target.value)}
                                                            className="tcds-input mt-1"
                                                        />
                                                    </label>
                                                </div>
                                                {(() => {
                                                    const editAudience = describeEffectiveAudience(
                                                        selectedDocScope,
                                                        editDocForm.data.confidentiality,
                                                        selectedDocOfficeLabel,
                                                    );
                                                    return (
                                                        <p
                                                            data-edit-effective-audience="true"
                                                            className={`rounded-md border px-2.5 py-2 text-[11px] leading-relaxed ${
                                                                editAudience.crossOfficeVisible
                                                                    ? 'border-amber-300 bg-amber-50/70 text-amber-950 dark:border-amber-700 dark:bg-amber-950/30 dark:text-amber-100'
                                                                    : 'border-[var(--border-subtle)] bg-[var(--surface-recessed)] text-[var(--ink-secondary)]'
                                                            }`}
                                                        >
                                                            <strong className="font-semibold">Effective access:</strong> {editAudience.explanation}
                                                        </p>
                                                    );
                                                })()}
                                                <div className="flex justify-end gap-2">
                                                    <button type="button" onClick={() => setEditingDocument(false)} className="municipal-secondary-button">
                                                        Cancel
                                                    </button>
                                                    <button type="submit" disabled={editDocForm.processing} className="municipal-primary-button">
                                                        Save Changes
                                                    </button>
                                                </div>
                                            </form>
                                        )}

                                        <form onSubmit={submitMoveDocument} className="flex flex-wrap items-end gap-2 border-t border-[var(--border-default)] pt-3">
                                            <label className="min-w-[12rem] flex-1 text-xs font-semibold text-[var(--ink-secondary)]">
                                                Move to folder (does not alter access authority)
                                                <select
                                                    value={moveDocForm.data.folder_id}
                                                    onChange={(e) => moveDocForm.setData('folder_id', e.target.value)}
                                                    className="tcds-input mt-1"
                                                >
                                                    <option value="">Drive Root</option>
                                                    {managed.allFolders
                                                        .filter((f) => !f.archivedAt)
                                                        .map((f) => (
                                                            <option key={f.id} value={f.id}>
                                                                {'— '.repeat(f.depth)}{f.name}
                                                            </option>
                                                        ))}
                                                </select>
                                            </label>
                                            <button type="submit" disabled={moveDocForm.processing} className="municipal-secondary-button">
                                                Move
                                            </button>
                                        </form>
                                    </>
                                ) : (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            router.post(
                                                `/documents/managed/documents/${managed.selectedDocument!.publicId}/restore`,
                                                {},
                                                { preserveScroll: true },
                                            )
                                        }
                                        className="municipal-primary-button"
                                    >
                                        <ArchiveRestore size={14} aria-hidden="true" />
                                        <span>Restore Document</span>
                                    </button>
                                )}
                            </div>
                        )}

                        {/* Immutable Versions Ledger */}
                        <div className="space-y-2">
                            <h3 className="flex items-center gap-1.5 text-xs font-bold uppercase tracking-wider text-[var(--ink-secondary)]">
                                <Shield size={14} aria-hidden="true" />
                                <span>Immutable Versions ({managed.selectedDocument.versions.length})</span>
                            </h3>
                            <ul className="space-y-2">
                                {managed.selectedDocument.versions.map((ver) => (
                                    <li
                                        key={ver.publicId}
                                        className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-[var(--border-subtle)] p-2.5 text-xs"
                                    >
                                        <div className="min-w-0 space-y-0.5">
                                            <p className="font-semibold text-[var(--ink-primary)]">
                                                v{ver.versionNumber} · {ver.originalName} ({formatByteSize(ver.sizeBytes)})
                                            </p>
                                            {ver.changeSummary && (
                                                <p className="text-[var(--ink-secondary)]">{ver.changeSummary}</p>
                                            )}
                                            <p className="font-mono text-[11px] text-[var(--ink-tertiary)]">
                                                {ver.uploadedByName ?? 'Unknown'} · {ver.createdAt ? formatDatePH(ver.createdAt) : '—'}
                                            </p>
                                        </div>
                                        <div className="flex items-center gap-1.5">
                                            {ver.previewUrl && (
                                                <a
                                                    href={ver.previewUrl}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="inline-flex items-center gap-1 rounded-md border border-[var(--border-default)] px-2.5 py-1.5 font-semibold text-[var(--ink-primary)] hover:bg-[var(--surface-hover)]"
                                                >
                                                    <Eye size={13} aria-hidden="true" />
                                                    <span>Preview</span>
                                                </a>
                                            )}
                                            <a
                                                href={ver.downloadUrl}
                                                className="inline-flex items-center gap-1 rounded-md border border-[var(--border-default)] px-2.5 py-1.5 font-semibold text-[var(--brand-ink)] hover:bg-[var(--surface-hover)]"
                                            >
                                                <Download size={13} aria-hidden="true" />
                                                <span>Download</span>
                                            </a>
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </div>

                        {/* Collapsible Audit History */}
                        <details className="rounded-lg border border-[var(--border-default)] p-3">
                            <summary className="flex cursor-pointer items-center gap-1.5 text-xs font-bold uppercase tracking-wider text-[var(--ink-secondary)]">
                                <History size={14} aria-hidden="true" />
                                <span>Activity Log ({managed.selectedDocument.auditHistory.length})</span>
                            </summary>
                            {managed.selectedDocument.auditHistory.length === 0 ? (
                                <p className="mt-2 text-xs text-[var(--ink-secondary)]">No activity recorded.</p>
                            ) : (
                                <ul className="mt-2 max-h-44 space-y-1.5 overflow-y-auto text-xs">
                                    {managed.selectedDocument.auditHistory.map((item) => (
                                        <li key={item.id} className="rounded border border-[var(--border-subtle)] p-2">
                                            <p className="font-semibold text-[var(--ink-primary)]">{item.description}</p>
                                            <p className="text-[11px] text-[var(--ink-tertiary)]">
                                                {item.actorName} · {item.createdAt ? formatDatePH(item.createdAt) : '—'}
                                            </p>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </details>
                    </div>
                )}
            </Dialog>

            {/* New Additional Workspace Dialog */}
            <Dialog
                open={showNewCollection}
                onClose={() => setShowNewCollection(false)}
                title="New File Workspace"
                description="Create an additional folder workspace for a dedicated program or project."
            >
                <form onSubmit={submitCreateCollection} className="space-y-3 text-sm">
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Scope
                        <select
                            value={collectionForm.data.scope_type}
                            onChange={(e) => collectionForm.setData('scope_type', e.target.value)}
                            className="tcds-input mt-1"
                        >
                            {managed.abilities.can_create_department_collection && (
                                <option value="department">My Office ({officeLabel})</option>
                            )}
                            {managed.abilities.can_create_municipal_collection && (
                                <option value="municipal">Municipal Shared</option>
                            )}
                        </select>
                    </label>
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Workspace Name
                        <input
                            type="text"
                            required
                            minLength={2}
                            maxLength={160}
                            value={collectionForm.data.name}
                            onChange={(e) => collectionForm.setData('name', e.target.value)}
                            className="tcds-input mt-1"
                            placeholder="e.g., Annual Budget Files"
                        />
                    </label>
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Description (Optional)
                        <input
                            type="text"
                            maxLength={500}
                            value={collectionForm.data.description}
                            onChange={(e) => collectionForm.setData('description', e.target.value)}
                            className="tcds-input mt-1"
                        />
                    </label>
                    <div className="flex justify-end gap-2 pt-2">
                        <button type="button" onClick={() => setShowNewCollection(false)} className="municipal-secondary-button">
                            Cancel
                        </button>
                        <button type="submit" disabled={collectionForm.processing} className="municipal-primary-button">
                            Create Workspace
                        </button>
                    </div>
                </form>
            </Dialog>

            {/* Create Folder Dialog */}
            <Dialog
                open={showNewFolder}
                onClose={() => setShowNewFolder(false)}
                title="New Folder"
                description={`Create a folder inside ${managed.selectedFolder ? managed.selectedFolder.name : workspaceTitle}.`}
            >
                <form onSubmit={submitCreateFolder} className="space-y-3 text-sm">
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Folder Name
                        <input
                            type="text"
                            required
                            maxLength={160}
                            value={folderForm.data.name}
                            onChange={(e) => folderForm.setData('name', e.target.value)}
                            className="tcds-input mt-1"
                            placeholder="e.g., 2026 Reports"
                        />
                    </label>
                    {folderForm.errors.name && (
                        <p role="alert" className="text-xs font-semibold text-[var(--status-danger-fg)]">{folderForm.errors.name}</p>
                    )}
                    <div className="flex justify-end gap-2 pt-2">
                        <button type="button" onClick={() => setShowNewFolder(false)} className="municipal-secondary-button">
                            Cancel
                        </button>
                        <button type="submit" disabled={folderForm.processing} className="municipal-primary-button">
                            Create Folder
                        </button>
                    </div>
                </form>
            </Dialog>

            {/* Rename Folder Dialog */}
            <Dialog open={Boolean(renameFolderTarget)} onClose={() => setRenameFolderTarget(null)} title="Rename Folder">
                <form onSubmit={submitRenameFolder} className="space-y-3 text-sm">
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        New Folder Name
                        <input
                            type="text"
                            required
                            maxLength={160}
                            value={renameForm.data.name}
                            onChange={(e) => renameForm.setData('name', e.target.value)}
                            className="tcds-input mt-1"
                        />
                    </label>
                    <div className="flex justify-end gap-2 pt-2">
                        <button type="button" onClick={() => setRenameFolderTarget(null)} className="municipal-secondary-button">
                            Cancel
                        </button>
                        <button type="submit" disabled={renameForm.processing} className="municipal-primary-button">
                            Save Name
                        </button>
                    </div>
                </form>
            </Dialog>

            {/* Move Folder Dialog */}
            <Dialog open={Boolean(moveFolderTarget)} onClose={() => setMoveFolderTarget(null)} title="Move Folder">
                <form onSubmit={submitMoveFolder} className="space-y-3 text-sm">
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Destination Folder
                        <select
                            value={moveFolderForm.data.parent_folder_id}
                            onChange={(e) => moveFolderForm.setData('parent_folder_id', e.target.value)}
                            className="tcds-input mt-1"
                        >
                            <option value="">Drive Root</option>
                            {managed.allFolders
                                .filter((f) => !f.archivedAt && f.publicId !== moveFolderTarget?.publicId)
                                .map((f) => (
                                    <option key={f.id} value={f.id}>
                                        {'— '.repeat(f.depth)}{f.name}
                                    </option>
                                ))}
                        </select>
                    </label>
                    <div className="flex justify-end gap-2 pt-2">
                        <button type="button" onClick={() => setMoveFolderTarget(null)} className="municipal-secondary-button">
                            Cancel
                        </button>
                        <button type="submit" disabled={moveFolderForm.processing} className="municipal-primary-button">
                            Move Folder
                        </button>
                    </div>
                </form>
            </Dialog>

            {/* Simplified Upload Document Dialog (File First + Progressive Disclosure) */}
            <Dialog
                open={showUploadDoc}
                onClose={() => setShowUploadDoc(false)}
                title="Upload File"
                description={`Upload to ${managed.selectedFolder ? managed.selectedFolder.name : workspaceTitle}. Allowed: ${managed.vocabularies.allowedExtensions.join(', ').toUpperCase()} up to ${managed.vocabularies.maxUploadMb} MB.`}
            >
                <form onSubmit={submitUploadDocument} className="space-y-3 text-sm">
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Choose File
                        <input
                            type="file"
                            required
                            onChange={(e) => {
                                const file = e.target.files?.[0] ?? null;
                                uploadDocForm.setData('file', file);
                                if (file && !uploadDocForm.data.title.trim()) {
                                    uploadDocForm.setData('title', titleFromFilename(file.name));
                                }
                            }}
                            className="tcds-input mt-1"
                        />
                    </label>
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Document Title
                        <input
                            type="text"
                            required
                            maxLength={200}
                            value={uploadDocForm.data.title}
                            onChange={(e) => uploadDocForm.setData('title', e.target.value)}
                            className="tcds-input mt-1"
                            placeholder="Automatically filled from filename — edit if needed"
                        />
                    </label>
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Access Level (Confidentiality)
                        <select
                            value={uploadDocForm.data.confidentiality}
                            onChange={(e) => uploadDocForm.setData('confidentiality', e.target.value)}
                            className="tcds-input mt-1"
                        >
                            {managed.vocabularies.confidentialities.map((c) => (
                                <option key={c} value={c}>
                                    {describeEffectiveAudience(activeScope, c, activeOfficeLabel).label}
                                </option>
                            ))}
                        </select>
                    </label>
                    {(() => {
                        const uploadAudience = describeEffectiveAudience(
                            activeScope,
                            uploadDocForm.data.confidentiality,
                            activeOfficeLabel,
                        );
                        return (
                            <p
                                data-upload-effective-audience="true"
                                className={`rounded-md border px-3 py-2 text-xs leading-relaxed ${
                                    uploadAudience.crossOfficeVisible
                                        ? 'border-amber-300 bg-amber-50/70 text-amber-950 dark:border-amber-700 dark:bg-amber-950/30 dark:text-amber-100'
                                        : 'border-[var(--border-subtle)] bg-[var(--surface-recessed)] text-[var(--ink-secondary)]'
                                }`}
                            >
                                <strong className="font-semibold">Effective access:</strong> {uploadAudience.explanation}
                            </p>
                        );
                    })()}

                    <details className="rounded-lg border border-[var(--border-default)] bg-[var(--surface-recessed)] p-3">
                        <summary className="cursor-pointer text-xs font-semibold text-[var(--ink-primary)]">
                            Optional details (description, type, classification, tags)
                        </summary>
                        <div className="mt-3 space-y-2.5">
                            <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                                Description (Optional)
                                <textarea
                                    rows={2}
                                    maxLength={2000}
                                    value={uploadDocForm.data.description}
                                    onChange={(e) => uploadDocForm.setData('description', e.target.value)}
                                    className="tcds-input mt-1"
                                />
                            </label>
                            <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                                <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                                    Document Type (Optional)
                                    <select
                                        value={uploadDocForm.data.document_type_code}
                                        onChange={(e) => uploadDocForm.setData('document_type_code', e.target.value)}
                                        className="tcds-input mt-1"
                                    >
                                        <option value="">Unspecified</option>
                                        {Object.entries(managed.vocabularies.documentTypes).map(([code, label]) => (
                                            <option key={code} value={code}>{label}</option>
                                        ))}
                                    </select>
                                </label>
                                <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                                    Functional Classification (Optional)
                                    <select
                                        value={uploadDocForm.data.functional_classification_code}
                                        onChange={(e) => uploadDocForm.setData('functional_classification_code', e.target.value)}
                                        className="tcds-input mt-1"
                                    >
                                        <option value="">Unspecified</option>
                                        {Object.entries(managed.vocabularies.functionalClassifications).map(([code, label]) => (
                                            <option key={code} value={code}>{label}</option>
                                        ))}
                                    </select>
                                </label>
                            </div>
                            <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                                External Reference (Optional)
                                <input
                                    type="text"
                                    maxLength={120}
                                    value={uploadDocForm.data.external_reference}
                                    onChange={(e) => uploadDocForm.setData('external_reference', e.target.value)}
                                    className="tcds-input mt-1"
                                    placeholder="Optional issuance or document number"
                                />
                            </label>
                            <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                                Tags (comma-separated, optional)
                                <input
                                    type="text"
                                    value={uploadDocForm.data.thematic_tags_input}
                                    onChange={(e) => uploadDocForm.setData('thematic_tags_input', e.target.value)}
                                    className="tcds-input mt-1"
                                    placeholder="e.g., budget, infrastructure, reports"
                                />
                            </label>
                        </div>
                    </details>

                    {Object.entries(uploadDocForm.errors).map(([field, err]) => (
                        <p key={field} role="alert" className="text-xs font-semibold text-[var(--status-danger-fg)]">{err}</p>
                    ))}

                    <div className="flex justify-end gap-2 pt-2">
                        <button type="button" onClick={() => setShowUploadDoc(false)} className="municipal-secondary-button">
                            Cancel
                        </button>
                        <button type="submit" disabled={uploadDocForm.processing} className="municipal-primary-button">
                            Upload Document
                        </button>
                    </div>
                </form>
            </Dialog>

            {/* Upload Immutable Version Dialog */}
            <Dialog
                open={Boolean(uploadVersionFor)}
                onClose={() => setUploadVersionFor(null)}
                title="Upload New Immutable Version"
                description="Prior versions remain permanently preserved and downloadable."
            >
                <form onSubmit={submitUploadVersion} className="space-y-3 text-sm">
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Choose Updated File
                        <input
                            type="file"
                            required
                            onChange={(e) => versionForm.setData('file', e.target.files?.[0] ?? null)}
                            className="tcds-input mt-1"
                        />
                    </label>
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        What changed? (Optional)
                        <input
                            type="text"
                            maxLength={500}
                            value={versionForm.data.change_summary}
                            onChange={(e) => versionForm.setData('change_summary', e.target.value)}
                            className="tcds-input mt-1"
                            placeholder="Brief note about this update"
                        />
                    </label>
                    <div className="flex justify-end gap-2 pt-2">
                        <button type="button" onClick={() => setUploadVersionFor(null)} className="municipal-secondary-button">
                            Cancel
                        </button>
                        <button type="submit" disabled={versionForm.processing} className="municipal-primary-button">
                            Upload Version
                        </button>
                    </div>
                </form>
            </Dialog>

            {/* Direct Document Manager Designation Dialog (Package A — Zero External Paperwork) */}
            <Dialog
                open={showCustodians}
                onClose={() => setShowCustodians(false)}
                title="Document Managers"
                description="Designate eligible employees who can upload, organize, and manage files. Changes are automatically audited."
            >
                <div className="space-y-4 text-sm">
                    <form onSubmit={submitGrantCustodian} className="space-y-3 rounded-lg border border-[var(--border-default)] p-3">
                        <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                            Access Scope
                            <select
                                value={custodianForm.data.scope_type}
                                onChange={(e) => {
                                    custodianForm.setData('scope_type', e.target.value);
                                    custodianForm.setData('user_id', '');
                                }}
                                className="tcds-input mt-1"
                            >
                                {managed.abilities.can_designate_department_custodian && (
                                    <option value="department">Office Document Manager ({officeLabel})</option>
                                )}
                                {managed.abilities.can_designate_municipal_custodian && (
                                    <option value="municipal">Municipal Document Manager</option>
                                )}
                            </select>
                        </label>
                        <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                            Employee
                            <select
                                required
                                value={custodianForm.data.user_id}
                                onChange={(e) => custodianForm.setData('user_id', e.target.value)}
                                className="tcds-input mt-1"
                            >
                                <option value="">Select eligible employee…</option>
                                {activeCandidates.map((c) => (
                                    <option key={c.user_id} value={c.user_id}>
                                        {c.name} ({c.email})
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                            Note (Optional)
                            <input
                                type="text"
                                maxLength={255}
                                value={custodianForm.data.notes}
                                onChange={(e) => custodianForm.setData('notes', e.target.value)}
                                className="tcds-input mt-1"
                                placeholder="Optional context (not required)"
                            />
                        </label>
                        {Object.entries(custodianForm.errors).map(([field, err]) => (
                            <p key={field} role="alert" className="text-xs font-semibold text-[var(--status-danger-fg)]">{err}</p>
                        ))}
                        <div className="flex justify-end">
                            <button type="submit" disabled={custodianForm.processing || !custodianForm.data.user_id} className="municipal-primary-button disabled:opacity-60">
                                Designate Manager
                            </button>
                        </div>
                    </form>

                    <div className="space-y-2">
                        <h3 className="text-xs font-bold uppercase tracking-wider text-[var(--ink-secondary)]">
                            Designated Managers ({managed.custodians.length})
                        </h3>
                        {managed.custodians.length === 0 ? (
                            <p className="text-xs text-[var(--ink-secondary)]">No document managers designated yet.</p>
                        ) : (
                            <ul className="max-h-56 space-y-1.5 overflow-y-auto text-xs">
                                {managed.custodians.map((record) => (
                                    <li
                                        key={record.id}
                                        className="flex items-center justify-between gap-2 rounded border border-[var(--border-subtle)] p-2"
                                    >
                                        <div className="min-w-0">
                                            <p className="font-semibold text-[var(--ink-primary)]">
                                                {record.userName}{' '}
                                                <span className="font-normal text-[var(--ink-secondary)]">
                                                    ({record.scopeType === 'municipal' ? 'Municipal' : record.departmentCode ?? 'Office'})
                                                </span>
                                            </p>
                                            <p className="text-[11px] text-[var(--ink-secondary)]">
                                                {record.revokedAt
                                                    ? `Revoked (${record.revocationReason ?? 'revoked'})`
                                                    : `Active · Assigned ${record.grantedAt ? formatDatePH(record.grantedAt) : ''}${record.grantedByName ? ` by ${record.grantedByName}` : ''}`}
                                            </p>
                                            {record.authorizationReference && (
                                                <p className="font-mono text-[11px] text-[var(--ink-tertiary)]">
                                                    Historical ref: {record.authorizationReference}
                                                </p>
                                            )}
                                        </div>
                                        {!record.revokedAt && managed.enabled && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    router.post(
                                                        `/documents/managed/custodians/${record.id}/revoke`,
                                                        {},
                                                        { preserveScroll: true },
                                                    )
                                                }
                                                className="shrink-0 rounded border border-red-300 px-2 py-1 text-xs font-semibold text-red-700 hover:bg-red-50"
                                            >
                                                Revoke
                                            </button>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </div>
            </Dialog>
        </div>
    );
}

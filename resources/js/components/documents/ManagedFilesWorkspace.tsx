import { router, useForm } from '@inertiajs/react';
import {
    Archive,
    ArchiveRestore,
    ChevronRight,
    Download,
    FileText,
    Folder,
    FolderPlus,
    FolderTree,
    History,
    LayoutGrid,
    List,
    Lock,
    Plus,
    RotateCcw,
    Search,
    Shield,
    Upload,
    Users,
} from 'lucide-react';
import { type FormEvent, useEffect, useId, useState } from 'react';
import { formatDatePH, humanizeSlug } from '../../lib/format';
import { Dialog, EmptyState, StatusBadge } from '../ui';
import {
    type ManagedFilesFilters,
    type ManagedFilesWorkspaceData,
    buildManagedQueryParams,
    formatByteSize,
} from './managedFilesTypes';

type Props = {
    managed: ManagedFilesWorkspaceData;
};

export default function ManagedFilesWorkspace({ managed }: Props) {
    const [searchText, setSearchText] = useState(managed.filters.managed_search);
    const [showNewCollection, setShowNewCollection] = useState(false);
    const [showNewFolder, setShowNewFolder] = useState(false);
    const [showUploadDoc, setShowUploadDoc] = useState(false);
    const [showCustodians, setShowCustodians] = useState(false);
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

    const canCreateAnyCollection =
        managed.abilities.can_create_department_collection || managed.abilities.can_create_municipal_collection;
    const canManageCustodians =
        managed.abilities.can_designate_department_custodian || managed.abilities.can_designate_municipal_custodian;
    const selectedCollection = managed.selectedCollection;
    const canManageSelected = Boolean(selectedCollection?.canManage && managed.enabled);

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

    const renameForm = useForm({
        name: '',
    });

    const moveFolderForm = useForm({
        parent_folder_id: '',
    });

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
        confidentiality: selectedCollection?.defaultConfidentiality ?? 'internal',
        external_reference: '',
        thematic_tags_input: '',
        change_summary: '',
        file: null,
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
        collection_id: '',
        authorization_reference: '',
        notes: '',
    });

    useEffect(() => {
        folderForm.setData('parent_folder_id', managed.selectedFolder ? String(managed.selectedFolder.id) : '');
        uploadDocForm.setData('folder_id', managed.selectedFolder ? String(managed.selectedFolder.id) : '');
    }, [managed.selectedFolder?.id]);

    useEffect(() => {
        moveDocForm.setData('folder_id', managed.selectedDocument?.folderId ? String(managed.selectedDocument.folderId) : '');
    }, [managed.selectedDocument?.publicId, managed.selectedDocument?.folderId]);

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
        if (!selectedCollection) return;
        folderForm.transform((data) => ({
            name: data.name,
            parent_folder_id: data.parent_folder_id ? Number(data.parent_folder_id) : null,
        }));
        folderForm.post(`/documents/managed/collections/${selectedCollection.publicId}/folders`, {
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
            onSuccess: () => {
                setRenameFolderTarget(null);
            },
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
            onSuccess: () => {
                setMoveFolderTarget(null);
            },
        });
    };

    const submitUploadDocument = (event: FormEvent) => {
        event.preventDefault();
        if (!selectedCollection) return;
        uploadDocForm.transform((data) => ({
            title: data.title,
            description: data.description || null,
            folder_id: data.folder_id ? Number(data.folder_id) : null,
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
        uploadDocForm.post(`/documents/managed/collections/${selectedCollection.publicId}/documents`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                uploadDocForm.reset('title', 'description', 'external_reference', 'thematic_tags_input', 'change_summary', 'file');
                setShowUploadDoc(false);
            },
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
            collection_id: data.collection_id ? Number(data.collection_id) : null,
            authorization_reference: data.authorization_reference || null,
            notes: data.notes || null,
        }));
        custodianForm.post('/documents/managed/custodians', {
            preserveScroll: true,
            onSuccess: () => {
                custodianForm.reset('user_id', 'collection_id', 'authorization_reference', 'notes');
            },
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
                            All stored collections, folders, immutable versions, and audit history remain preserved and downloadable for authorized personnel.
                        </p>
                    </div>
                </div>
            )}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-[270px_minmax(0,1fr)]">
                {/* Institutional Collections Sidebar */}
                <aside aria-label="Institutional collections" className="tcds-card flex flex-col gap-3 p-3.5">
                    <div className="flex items-center justify-between gap-2">
                        <h2 className="flex items-center gap-1.5 text-sm font-bold text-[var(--ink-primary)]">
                            <FolderTree size={16} aria-hidden="true" />
                            <span>Collections</span>
                        </h2>
                        <div className="flex items-center gap-1">
                            {canManageCustodians && (
                                <button
                                    type="button"
                                    onClick={() => setShowCustodians(true)}
                                    className="inline-flex min-h-9 items-center gap-1 rounded-md border border-[var(--border-default)] px-2 text-xs font-semibold text-[var(--ink-secondary)] hover:bg-[var(--surface-hover)] hover:text-[var(--ink-primary)]"
                                    title="Manage designated custodians"
                                >
                                    <Users size={14} aria-hidden="true" />
                                    <span className="sr-only sm:not-sr-only">Custodians</span>
                                </button>
                            )}
                            {canCreateAnyCollection && (
                                <button
                                    type="button"
                                    onClick={() => setShowNewCollection(true)}
                                    className="inline-flex min-h-9 items-center gap-1 rounded-md bg-[var(--brand-primary)] px-2.5 text-xs font-semibold text-white hover:opacity-95"
                                >
                                    <Plus size={14} aria-hidden="true" />
                                    <span>New</span>
                                </button>
                            )}
                        </div>
                    </div>

                    {managed.collections.length === 0 ? (
                        <p className="rounded-lg border border-dashed border-[var(--border-default)] p-3 text-xs text-[var(--ink-secondary)]">
                            No institutional collections available yet for your office or municipal scope.
                        </p>
                    ) : (
                        <ul className="space-y-1.5">
                            {managed.collections.map((col) => {
                                const isActive = selectedCollection?.publicId === col.publicId;
                                return (
                                    <li key={col.publicId}>
                                        <button
                                            type="button"
                                            aria-current={isActive ? 'true' : undefined}
                                            onClick={() =>
                                                navigate({
                                                    collection: col.publicId,
                                                    folder: null,
                                                    managed_document: null,
                                                })
                                            }
                                            className={`flex w-full flex-col items-start gap-1 rounded-lg border px-3 py-2 text-left transition-colors ${
                                                isActive
                                                    ? 'border-[var(--brand-primary)] bg-[var(--brand-soft)] text-[var(--brand-ink)]'
                                                    : 'border-transparent text-[var(--ink-primary)] hover:bg-[var(--surface-hover)]'
                                            }`}
                                        >
                                            <div className="flex w-full items-center justify-between gap-2">
                                                <span className="truncate text-sm font-semibold">{col.name}</span>
                                                <StatusBadge tone={col.scopeType === 'municipal' ? 'info' : 'neutral'}>
                                                    {col.scopeType === 'municipal' ? 'Municipal' : col.departmentCode ?? 'Office'}
                                                </StatusBadge>
                                            </div>
                                            {col.archivedAt && (
                                                <span className="text-[11px] font-semibold text-amber-700">Archived</span>
                                            )}
                                        </button>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </aside>

                {/* Main Managed Files Workspace */}
                <section aria-label="Managed files workspace" className="min-w-0 space-y-4">
                    {!selectedCollection ? (
                        <EmptyState
                            icon={<FolderTree size={26} aria-hidden="true" />}
                            title="Select or create an institutional collection"
                            description="Institutional collections hold logical nested folders and immutable managed document versions separate from transaction evidence."
                            action={
                                canCreateAnyCollection ? (
                                    <button
                                        type="button"
                                        onClick={() => setShowNewCollection(true)}
                                        className="municipal-primary-button"
                                    >
                                        <Plus size={15} aria-hidden="true" />
                                        <span>Create Collection</span>
                                    </button>
                                ) : undefined
                            }
                        />
                    ) : (
                        <>
                            {/* Collection Header & Breadcrumbs */}
                            <div className="tcds-card space-y-3 p-4">
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div className="min-w-0 space-y-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <h2 className="text-base font-bold text-[var(--ink-primary)]">
                                                {selectedCollection.name}
                                            </h2>
                                            <StatusBadge tone={selectedCollection.scopeType === 'municipal' ? 'info' : 'neutral'}>
                                                {selectedCollection.scopeType === 'municipal'
                                                    ? 'Municipal Scope'
                                                    : `${selectedCollection.departmentCode ?? 'Department'} Custody`}
                                            </StatusBadge>
                                            {selectedCollection.archivedAt && (
                                                <StatusBadge tone="warn">Archived</StatusBadge>
                                            )}
                                        </div>
                                        {selectedCollection.description && (
                                            <p className="text-xs text-[var(--ink-secondary)]">{selectedCollection.description}</p>
                                        )}
                                    </div>

                                    <div className="flex flex-wrap items-center gap-2">
                                        {canManageSelected && !selectedCollection.archivedAt && (
                                            <>
                                                <button
                                                    type="button"
                                                    onClick={() => setShowNewFolder(true)}
                                                    className="municipal-secondary-button"
                                                >
                                                    <FolderPlus size={15} aria-hidden="true" />
                                                    <span>New Folder</span>
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => setShowUploadDoc(true)}
                                                    className="municipal-primary-button"
                                                >
                                                    <Upload size={15} aria-hidden="true" />
                                                    <span>Upload Document</span>
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        router.post(
                                                            `/documents/managed/collections/${selectedCollection.publicId}/archive`,
                                                            {},
                                                            { preserveScroll: true },
                                                        )
                                                    }
                                                    className="municipal-secondary-button"
                                                    title="Reversibly archive this collection"
                                                >
                                                    <Archive size={15} aria-hidden="true" />
                                                    <span>Archive Collection</span>
                                                </button>
                                            </>
                                        )}
                                        {canManageSelected && selectedCollection.archivedAt && (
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
                                                <span>Restore Collection</span>
                                            </button>
                                        )}
                                    </div>
                                </div>

                                {/* Breadcrumb Navigation */}
                                <nav aria-label="Folder breadcrumb" className="flex flex-wrap items-center gap-1 border-t border-[var(--border-subtle)] pt-2.5 text-xs font-semibold">
                                    <button
                                        type="button"
                                        onClick={() => navigate({ folder: null, managed_document: null })}
                                        className={`rounded px-1.5 py-1 hover:bg-[var(--surface-hover)] ${
                                            managed.breadcrumbs.length === 0
                                                ? 'text-[var(--brand-ink)]'
                                                : 'text-[var(--ink-secondary)]'
                                        }`}
                                    >
                                        {selectedCollection.name}
                                    </button>
                                    {managed.breadcrumbs.map((crumb, index) => {
                                        const isLast = index === managed.breadcrumbs.length - 1;
                                        return (
                                            <span key={crumb.publicId} className="inline-flex items-center gap-1">
                                                <ChevronRight size={13} aria-hidden="true" className="text-[var(--ink-tertiary)]" />
                                                <button
                                                    type="button"
                                                    aria-current={isLast ? 'page' : undefined}
                                                    onClick={() => navigate({ folder: crumb.publicId, managed_document: null })}
                                                    className={`rounded px-1.5 py-1 hover:bg-[var(--surface-hover)] ${
                                                        isLast ? 'text-[var(--brand-ink)]' : 'text-[var(--ink-secondary)]'
                                                    }`}
                                                >
                                                    {crumb.name}
                                                </button>
                                            </span>
                                        );
                                    })}
                                </nav>
                            </div>

                            {/* Search, Metadata Filters & List/Grid Toggle */}
                            <search>
                                <form onSubmit={submitSearch} aria-label="Search managed files" className="tcds-card flex flex-wrap items-end gap-2.5 p-3">
                                    <div className="min-w-[13rem] flex-1">
                                        <label htmlFor={searchId} className="sr-only">Search managed documents</label>
                                        <div className="relative">
                                            <Search size={16} aria-hidden="true" className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--ink-secondary)]" />
                                            <input
                                                id={searchId}
                                                type="search"
                                                value={searchText}
                                                onChange={(e) => setSearchText(e.target.value)}
                                                placeholder="Search title, reference, tag…"
                                                className="tcds-input pl-9"
                                            />
                                        </div>
                                    </div>

                                    <div className="w-full sm:w-40">
                                        <label htmlFor={confFilterId} className="sr-only">Confidentiality</label>
                                        <select
                                            id={confFilterId}
                                            value={managed.filters.managed_confidentiality}
                                            onChange={(e) => navigate({ managed_confidentiality: e.target.value, managed_document: null })}
                                            className="tcds-input"
                                        >
                                            <option value="">Confidentiality: All</option>
                                            {managed.vocabularies.confidentialities.map((c) => (
                                                <option key={c} value={c}>{humanizeSlug(c)}</option>
                                            ))}
                                        </select>
                                    </div>

                                    <div className="w-full sm:w-44">
                                        <label htmlFor={typeFilterId} className="sr-only">Document Type</label>
                                        <select
                                            id={typeFilterId}
                                            value={managed.filters.managed_document_type}
                                            onChange={(e) => navigate({ managed_document_type: e.target.value, managed_document: null })}
                                            className="tcds-input"
                                        >
                                            <option value="">Doc Type: All</option>
                                            {Object.entries(managed.vocabularies.documentTypes).map(([code, label]) => (
                                                <option key={code} value={code}>{code} — {label}</option>
                                            ))}
                                        </select>
                                    </div>

                                    <div className="w-full sm:w-44">
                                        <label htmlFor={classFilterId} className="sr-only">Functional Classification</label>
                                        <select
                                            id={classFilterId}
                                            value={managed.filters.managed_classification}
                                            onChange={(e) => navigate({ managed_classification: e.target.value, managed_document: null })}
                                            className="tcds-input"
                                        >
                                            <option value="">Classification: All</option>
                                            {Object.entries(managed.vocabularies.functionalClassifications).map(([code, label]) => (
                                                <option key={code} value={code}>{code} — {label}</option>
                                            ))}
                                        </select>
                                    </div>

                                    {selectedCollection.canViewArchived && (
                                        <label className="inline-flex min-h-10 cursor-pointer items-center gap-1.5 rounded-md border border-[var(--border-default)] px-2.5 text-xs font-semibold text-[var(--ink-secondary)]">
                                            <input
                                                type="checkbox"
                                                checked={managed.filters.include_archived}
                                                onChange={(e) => navigate({ include_archived: e.target.checked, managed_document: null })}
                                            />
                                            <span>Archived</span>
                                        </label>
                                    )}

                                    <div className="flex items-center gap-1.5">
                                        <button type="submit" className="municipal-primary-button">Search</button>
                                        {hasActiveFilters && (
                                            <button type="button" onClick={resetFilters} className="municipal-secondary-button">
                                                <RotateCcw size={15} aria-hidden="true" />
                                                <span>Reset</span>
                                            </button>
                                        )}
                                        <div role="group" aria-label="Display layout" className="inline-flex rounded-lg border border-[var(--border-default)] p-0.5">
                                            <button
                                                type="button"
                                                aria-pressed={managed.filters.managed_view === 'list'}
                                                aria-label="List view"
                                                onClick={() => navigate({ managed_view: 'list' })}
                                                className={`inline-flex h-9 w-9 items-center justify-center rounded-md ${
                                                    managed.filters.managed_view === 'list'
                                                        ? 'bg-[var(--brand-primary)] text-white'
                                                        : 'text-[var(--ink-secondary)] hover:bg-[var(--surface-hover)]'
                                                }`}
                                            >
                                                <List size={15} aria-hidden="true" />
                                            </button>
                                            <button
                                                type="button"
                                                aria-pressed={managed.filters.managed_view === 'grid'}
                                                aria-label="Grid view"
                                                onClick={() => navigate({ managed_view: 'grid' })}
                                                className={`inline-flex h-9 w-9 items-center justify-center rounded-md ${
                                                    managed.filters.managed_view === 'grid'
                                                        ? 'bg-[var(--brand-primary)] text-white'
                                                        : 'text-[var(--ink-secondary)] hover:bg-[var(--surface-hover)]'
                                                }`}
                                            >
                                                <LayoutGrid size={15} aria-hidden="true" />
                                            </button>
                                        </div>
                                    </div>
                                </form>
                            </search>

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
                                                className="tcds-card flex items-center justify-between gap-2 p-3"
                                            >
                                                <button
                                                    type="button"
                                                    onClick={() => navigate({ folder: folder.publicId, managed_document: null })}
                                                    className="flex min-w-0 flex-1 items-center gap-2.5 text-left"
                                                >
                                                    <Folder size={18} aria-hidden="true" className="shrink-0 text-[var(--brand-primary)]" />
                                                    <div className="min-w-0">
                                                        <p className="truncate text-sm font-semibold text-[var(--ink-primary)] hover:underline">
                                                            {folder.name}
                                                        </p>
                                                        {folder.archivedAt && (
                                                            <span className="text-[11px] font-semibold text-amber-700">Archived</span>
                                                        )}
                                                    </div>
                                                </button>
                                                {canManageSelected && (
                                                    <div className="flex shrink-0 items-center gap-1">
                                                        {!folder.archivedAt ? (
                                                            <>
                                                                <button
                                                                    type="button"
                                                                    onClick={() => {
                                                                        renameForm.setData('name', folder.name);
                                                                        setRenameFolderTarget({ publicId: folder.publicId, name: folder.name });
                                                                    }}
                                                                    className="rounded px-2 py-1 text-xs font-semibold text-[var(--ink-secondary)] hover:bg-[var(--surface-hover)]"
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
                                                                    className="rounded px-2 py-1 text-xs font-semibold text-[var(--ink-secondary)] hover:bg-[var(--surface-hover)]"
                                                                >
                                                                    Move
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    aria-label={`Archive folder ${folder.name}`}
                                                                    onClick={() =>
                                                                        router.post(
                                                                            `/documents/managed/folders/${folder.publicId}/archive`,
                                                                            {},
                                                                            { preserveScroll: true },
                                                                        )
                                                                    }
                                                                    className="rounded p-1.5 text-[var(--ink-secondary)] hover:bg-[var(--surface-hover)]"
                                                                >
                                                                    <Archive size={14} aria-hidden="true" />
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
                                                                className="rounded px-2 py-1 text-xs font-semibold text-[var(--brand-ink)] hover:bg-[var(--surface-hover)]"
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

                            {/* Documents List / Grid */}
                            {managed.documents.length === 0 ? (
                                <EmptyState
                                    icon={<FileText size={24} aria-hidden="true" />}
                                    title="No managed documents in this view"
                                    description={
                                        hasActiveFilters
                                            ? 'No documents match your active filters.'
                                            : 'Upload an institutional document or navigate into a subfolder.'
                                    }
                                    action={
                                        hasActiveFilters ? (
                                            <button type="button" onClick={resetFilters} className="municipal-secondary-button">
                                                Clear filters
                                            </button>
                                        ) : canManageSelected && !selectedCollection.archivedAt ? (
                                            <button type="button" onClick={() => setShowUploadDoc(true)} className="municipal-primary-button">
                                                <Upload size={15} aria-hidden="true" />
                                                <span>Upload Document</span>
                                            </button>
                                        ) : undefined
                                    }
                                />
                            ) : managed.filters.managed_view === 'grid' ? (
                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                                    {managed.documents.map((doc) => (
                                        <article key={doc.publicId} className="tcds-card flex flex-col justify-between gap-3 p-4">
                                            <div className="space-y-2">
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <StatusBadge tone="neutral">v{doc.currentVersionNumber}</StatusBadge>
                                                    <StatusBadge tone={doc.confidentiality === 'restricted' || doc.confidentiality === 'confidential' ? 'warn' : 'info'}>
                                                        {humanizeSlug(doc.confidentiality)}
                                                    </StatusBadge>
                                                    {doc.documentTypeCode && (
                                                        <StatusBadge tone="neutral">Type: {doc.documentTypeCode}</StatusBadge>
                                                    )}
                                                    {doc.functionalClassificationCode && (
                                                        <StatusBadge tone="neutral">Class: {doc.functionalClassificationCode}</StatusBadge>
                                                    )}
                                                    {doc.archivedAt && <StatusBadge tone="warn">Archived</StatusBadge>}
                                                </div>
                                                <button
                                                    type="button"
                                                    onClick={() => navigate({ managed_document: doc.publicId })}
                                                    className="block text-left text-sm font-bold text-[var(--ink-primary)] hover:text-[var(--brand-ink)] hover:underline"
                                                >
                                                    {doc.title}
                                                </button>
                                                {doc.externalReference && (
                                                    <p className="font-mono text-xs text-[var(--ink-secondary)]">Ref: {doc.externalReference}</p>
                                                )}
                                                {doc.currentVersion && (
                                                    <p className="truncate text-xs text-[var(--ink-secondary)]">
                                                        {doc.currentVersion.originalName} · {formatByteSize(doc.currentVersion.sizeBytes)}
                                                    </p>
                                                )}
                                            </div>
                                            <div className="flex items-center justify-between border-t border-[var(--border-subtle)] pt-2.5 text-xs">
                                                <span className="text-[var(--ink-secondary)]">
                                                    {doc.updatedAt ? formatDatePH(doc.updatedAt) : '—'}
                                                </span>
                                                <div className="flex items-center gap-2">
                                                    {doc.currentVersion && (
                                                        <a
                                                            href={doc.currentVersion.downloadUrl}
                                                            className="inline-flex items-center gap-1 font-semibold text-[var(--brand-ink)] hover:underline"
                                                        >
                                                            <Download size={13} aria-hidden="true" />
                                                            <span>Download</span>
                                                        </a>
                                                    )}
                                                    <button
                                                        type="button"
                                                        onClick={() => navigate({ managed_document: doc.publicId })}
                                                        className="font-semibold text-[var(--ink-primary)] hover:underline"
                                                    >
                                                        Details
                                                    </button>
                                                </div>
                                            </div>
                                        </article>
                                    ))}
                                </div>
                            ) : (
                                <div tabIndex={0} role="region" aria-label="Managed documents table" className="tcds-table-region">
                                    <table className="tcds-table" data-stack-mobile="true">
                                        <thead>
                                            <tr>
                                                <th scope="col" className="!px-3">Document &amp; Reference</th>
                                                <th scope="col" className="!px-3">Type / Class</th>
                                                <th scope="col" className="!px-3">Confidentiality</th>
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
                                                        <div className="mt-0.5 flex flex-wrap items-center gap-2 text-xs text-[var(--ink-secondary)]">
                                                            {doc.externalReference && (
                                                                <span className="font-mono">{doc.externalReference}</span>
                                                            )}
                                                            {doc.currentVersion && (
                                                                <span>
                                                                    {doc.currentVersion.originalName} ({formatByteSize(doc.currentVersion.sizeBytes)})
                                                                </span>
                                                            )}
                                                            {doc.archivedAt && (
                                                                <StatusBadge tone="warn">Archived</StatusBadge>
                                                            )}
                                                        </div>
                                                    </th>
                                                    <td data-label="Type / Class" className="!px-3 text-xs">
                                                        <div className="flex flex-wrap gap-1">
                                                            {doc.documentTypeCode && (
                                                                <StatusBadge tone="neutral">{doc.documentTypeCode}</StatusBadge>
                                                            )}
                                                            {doc.functionalClassificationCode && (
                                                                <StatusBadge tone="info">{doc.functionalClassificationCode}</StatusBadge>
                                                            )}
                                                            {!doc.documentTypeCode && !doc.functionalClassificationCode && (
                                                                <span className="text-[var(--ink-tertiary)]">—</span>
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td data-label="Confidentiality" className="!px-3">
                                                        <StatusBadge tone={doc.confidentiality === 'restricted' || doc.confidentiality === 'confidential' ? 'warn' : 'neutral'}>
                                                            {humanizeSlug(doc.confidentiality)}
                                                        </StatusBadge>
                                                    </td>
                                                    <td data-label="Version" className="!px-3 font-mono text-xs font-bold">
                                                        v{doc.currentVersionNumber}
                                                    </td>
                                                    <td data-label="Updated" className="!px-3 whitespace-nowrap text-xs text-[var(--ink-secondary)]">
                                                        {doc.updatedAt ? formatDatePH(doc.updatedAt) : '—'}
                                                    </td>
                                                    <td data-label="Actions" className="!px-3 text-right">
                                                        <div className="inline-flex items-center gap-2">
                                                            {doc.currentVersion && (
                                                                <a
                                                                    href={doc.currentVersion.downloadUrl}
                                                                    className="inline-flex items-center gap-1 rounded-md border border-[var(--border-default)] px-2.5 py-1 text-xs font-semibold text-[var(--ink-primary)] hover:bg-[var(--surface-hover)]"
                                                                >
                                                                    <Download size={13} aria-hidden="true" />
                                                                    <span>Download</span>
                                                                </a>
                                                            )}
                                                            <button
                                                                type="button"
                                                                onClick={() => navigate({ managed_document: doc.publicId })}
                                                                className="rounded-md bg-[var(--surface-recessed)] px-2.5 py-1 text-xs font-semibold text-[var(--brand-ink)] hover:bg-[var(--surface-hover)]"
                                                            >
                                                                Inspect
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </>
                    )}
                </section>
            </div>

            {/* Document Details, Immutable Versions & Audit History Dialog */}
            <Dialog
                open={Boolean(managed.selectedDocument)}
                onClose={() => navigate({ managed_document: null })}
                title={managed.selectedDocument?.title ?? 'Managed Document'}
                description="Immutable institutional version ledger, metadata identity, and audit trail."
            >
                {managed.selectedDocument && (
                    <div className="space-y-4 text-sm">
                        <div className="flex flex-wrap items-center gap-2">
                            <StatusBadge tone="neutral">v{managed.selectedDocument.currentVersionNumber}</StatusBadge>
                            <StatusBadge tone={managed.selectedDocument.confidentiality === 'restricted' || managed.selectedDocument.confidentiality === 'confidential' ? 'warn' : 'info'}>
                                Confidentiality: {humanizeSlug(managed.selectedDocument.confidentiality)}
                            </StatusBadge>
                            {managed.selectedDocument.documentTypeCode && (
                                <StatusBadge tone="neutral">
                                    Document Type: {managed.selectedDocument.documentTypeCode}
                                </StatusBadge>
                            )}
                            {managed.selectedDocument.functionalClassificationCode && (
                                <StatusBadge tone="info">
                                    Classification: {managed.selectedDocument.functionalClassificationCode}
                                </StatusBadge>
                            )}
                            {managed.selectedDocument.archivedAt && (
                                <StatusBadge tone="warn">Archived</StatusBadge>
                            )}
                        </div>

                        <dl className="grid grid-cols-1 gap-2 rounded-lg border border-[var(--border-subtle)] bg-[var(--surface-recessed)] p-3 text-xs sm:grid-cols-2">
                            <div>
                                <dt className="font-semibold text-[var(--ink-secondary)]">Institutional Owner</dt>
                                <dd className="mt-0.5 font-medium text-[var(--ink-primary)]">
                                    {managed.selectedDocument.ownerDepartment
                                        ? `${managed.selectedDocument.ownerDepartment.name} (${managed.selectedDocument.ownerDepartment.code ?? 'Office'})`
                                        : 'Municipal Institutional Collection'}
                                </dd>
                            </div>
                            <div>
                                <dt className="font-semibold text-[var(--ink-secondary)]">External Reference</dt>
                                <dd className="mt-0.5 font-mono text-[var(--ink-primary)]">
                                    {managed.selectedDocument.externalReference || 'None'}
                                </dd>
                            </div>
                            <div>
                                <dt className="font-semibold text-[var(--ink-secondary)]">Logical Folder</dt>
                                <dd className="mt-0.5 text-[var(--ink-primary)]">
                                    {managed.selectedDocument.folderName || 'Collection Root'}
                                </dd>
                            </div>
                            <div>
                                <dt className="font-semibold text-[var(--ink-secondary)]">Created By</dt>
                                <dd className="mt-0.5 text-[var(--ink-primary)]">
                                    {managed.selectedDocument.createdByName || 'Unknown'}
                                </dd>
                            </div>
                        </dl>

                        {managed.selectedDocument.description && (
                            <p className="text-xs leading-relaxed text-[var(--ink-secondary)]">
                                {managed.selectedDocument.description}
                            </p>
                        )}

                        {managed.selectedDocument.thematicTags.length > 0 && (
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
                        {canManageSelected && (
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
                                                <span>Upload New Immutable Version</span>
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

                                        <form onSubmit={submitMoveDocument} className="flex flex-wrap items-end gap-2">
                                            <label className="min-w-[12rem] flex-1 text-xs font-semibold text-[var(--ink-secondary)]">
                                                Move within same collection (does not alter access authority)
                                                <select
                                                    value={moveDocForm.data.folder_id}
                                                    onChange={(e) => moveDocForm.setData('folder_id', e.target.value)}
                                                    className="tcds-input mt-1"
                                                >
                                                    <option value="">Collection Root</option>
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
                                                SHA-256: {ver.checksumSha256.slice(0, 16)}… · {ver.uploadedByName ?? 'Unknown'} ·{' '}
                                                {ver.createdAt ? formatDatePH(ver.createdAt) : '—'}
                                            </p>
                                        </div>
                                        <a
                                            href={ver.downloadUrl}
                                            className="inline-flex items-center gap-1 rounded-md border border-[var(--border-default)] px-2.5 py-1.5 font-semibold text-[var(--brand-ink)] hover:bg-[var(--surface-hover)]"
                                        >
                                            <Download size={13} aria-hidden="true" />
                                            <span>Download v{ver.versionNumber}</span>
                                        </a>
                                    </li>
                                ))}
                            </ul>
                        </div>

                        {/* Audit History */}
                        <div className="space-y-2">
                            <h3 className="flex items-center gap-1.5 text-xs font-bold uppercase tracking-wider text-[var(--ink-secondary)]">
                                <History size={14} aria-hidden="true" />
                                <span>Audit History</span>
                            </h3>
                            {managed.selectedDocument.auditHistory.length === 0 ? (
                                <p className="text-xs text-[var(--ink-secondary)]">No audit events recorded.</p>
                            ) : (
                                <ul className="max-h-44 space-y-1.5 overflow-y-auto text-xs">
                                    {managed.selectedDocument.auditHistory.map((item) => (
                                        <li key={item.id} className="rounded border border-[var(--border-subtle)] p-2">
                                            <p className="font-semibold text-[var(--ink-primary)]">{item.description}</p>
                                            <p className="text-[11px] text-[var(--ink-tertiary)]">
                                                {item.actorName} · {item.action} · {item.createdAt ? formatDatePH(item.createdAt) : '—'}
                                            </p>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </div>
                )}
            </Dialog>

            {/* Create Collection Dialog */}
            <Dialog
                open={showNewCollection}
                onClose={() => setShowNewCollection(false)}
                title="New Institutional Collection"
                description="Create an office-scoped or municipal institutional document collection."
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
                                <option value="department">Department Collection ({managed.abilities.office_code ?? 'My Office'})</option>
                            )}
                            {managed.abilities.can_create_municipal_collection && (
                                <option value="municipal">Municipal Collection</option>
                            )}
                        </select>
                    </label>
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Collection Name
                        <input
                            type="text"
                            required
                            maxLength={160}
                            value={collectionForm.data.name}
                            onChange={(e) => collectionForm.setData('name', e.target.value)}
                            className="tcds-input mt-1"
                            placeholder="e.g., Office Administrative Issuances"
                        />
                    </label>
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Description
                        <textarea
                            rows={2}
                            maxLength={500}
                            value={collectionForm.data.description}
                            onChange={(e) => collectionForm.setData('description', e.target.value)}
                            className="tcds-input mt-1"
                        />
                    </label>
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Default Confidentiality
                        <select
                            value={collectionForm.data.default_confidentiality}
                            onChange={(e) => collectionForm.setData('default_confidentiality', e.target.value)}
                            className="tcds-input mt-1"
                        >
                            {managed.vocabularies.confidentialities.map((c) => (
                                <option key={c} value={c}>{humanizeSlug(c)}</option>
                            ))}
                        </select>
                    </label>
                    <div className="flex justify-end gap-2 pt-2">
                        <button type="button" onClick={() => setShowNewCollection(false)} className="municipal-secondary-button">
                            Cancel
                        </button>
                        <button type="submit" disabled={collectionForm.processing} className="municipal-primary-button">
                            Create Collection
                        </button>
                    </div>
                </form>
            </Dialog>

            {/* Create Folder Dialog */}
            <Dialog
                open={showNewFolder}
                onClose={() => setShowNewFolder(false)}
                title="Create Logical Folder"
                description="Add a nested folder inside the active institutional collection."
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
                            placeholder="e.g., 2026 Work Plans"
                        />
                    </label>
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Parent Folder
                        <select
                            value={folderForm.data.parent_folder_id}
                            onChange={(e) => folderForm.setData('parent_folder_id', e.target.value)}
                            className="tcds-input mt-1"
                        >
                            <option value="">Collection Root</option>
                            {managed.allFolders
                                .filter((f) => !f.archivedAt)
                                .map((f) => (
                                    <option key={f.id} value={f.id}>
                                        {'— '.repeat(f.depth)}{f.name}
                                    </option>
                                ))}
                        </select>
                    </label>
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
            <Dialog
                open={Boolean(renameFolderTarget)}
                onClose={() => setRenameFolderTarget(null)}
                title="Rename Folder"
                description="Rename this logical folder without altering stored files or access authority."
            >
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
            <Dialog
                open={Boolean(moveFolderTarget)}
                onClose={() => setMoveFolderTarget(null)}
                title={`Move Folder: ${moveFolderTarget?.name ?? ''}`}
                description="Logical moves stay inside this collection and never change access authority."
            >
                <form onSubmit={submitMoveFolder} className="space-y-3 text-sm">
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Destination Parent Folder
                        <select
                            value={moveFolderForm.data.parent_folder_id}
                            onChange={(e) => moveFolderForm.setData('parent_folder_id', e.target.value)}
                            className="tcds-input mt-1"
                        >
                            <option value="">Collection Root</option>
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

            {/* Upload Managed Document Dialog */}
            <Dialog
                open={showUploadDoc}
                onClose={() => setShowUploadDoc(false)}
                title="Upload Managed Document (v1)"
                description={`Allowed: ${managed.vocabularies.allowedExtensions.join(', ').toUpperCase()} up to ${managed.vocabularies.maxUploadMb} MB.`}
            >
                <form onSubmit={submitUploadDocument} className="space-y-3 text-sm">
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Document Title
                        <input
                            type="text"
                            required
                            maxLength={200}
                            value={uploadDocForm.data.title}
                            onChange={(e) => uploadDocForm.setData('title', e.target.value)}
                            className="tcds-input mt-1"
                        />
                    </label>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                            Document Type (Optional)
                            <select
                                value={uploadDocForm.data.document_type_code}
                                onChange={(e) => uploadDocForm.setData('document_type_code', e.target.value)}
                                className="tcds-input mt-1"
                            >
                                <option value="">Unspecified</option>
                                {Object.entries(managed.vocabularies.documentTypes).map(([code, label]) => (
                                    <option key={code} value={code}>{code} — {label}</option>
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
                                    <option key={code} value={code}>{code} — {label}</option>
                                ))}
                            </select>
                        </label>
                    </div>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                            Confidentiality
                            <select
                                value={uploadDocForm.data.confidentiality}
                                onChange={(e) => uploadDocForm.setData('confidentiality', e.target.value)}
                                className="tcds-input mt-1"
                            >
                                {managed.vocabularies.confidentialities.map((c) => (
                                    <option key={c} value={c}>{humanizeSlug(c)}</option>
                                ))}
                            </select>
                        </label>
                        <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                            External Reference (Optional)
                            <input
                                type="text"
                                maxLength={120}
                                value={uploadDocForm.data.external_reference}
                                onChange={(e) => uploadDocForm.setData('external_reference', e.target.value)}
                                className="tcds-input mt-1"
                                placeholder="Retained external issuance no."
                            />
                        </label>
                    </div>
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Thematic Tags (comma-separated, optional)
                        <input
                            type="text"
                            value={uploadDocForm.data.thematic_tags_input}
                            onChange={(e) => uploadDocForm.setData('thematic_tags_input', e.target.value)}
                            className="tcds-input mt-1"
                            placeholder="e.g., climate change, drrm, tourism"
                        />
                    </label>
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        File
                        <input
                            type="file"
                            required
                            onChange={(e) => uploadDocForm.setData('file', e.target.files?.[0] ?? null)}
                            className="tcds-input mt-1"
                        />
                    </label>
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
                description="Prior versions and stored bytes remain permanently preserved and downloadable."
            >
                <form onSubmit={submitUploadVersion} className="space-y-3 text-sm">
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        Change Summary
                        <input
                            type="text"
                            maxLength={500}
                            value={versionForm.data.change_summary}
                            onChange={(e) => versionForm.setData('change_summary', e.target.value)}
                            className="tcds-input mt-1"
                            placeholder="Describe what changed in this revision"
                        />
                    </label>
                    <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                        File
                        <input
                            type="file"
                            required
                            onChange={(e) => versionForm.setData('file', e.target.files?.[0] ?? null)}
                            className="tcds-input mt-1"
                        />
                    </label>
                    <div className="flex justify-end gap-2 pt-2">
                        <button type="button" onClick={() => setUploadVersionFor(null)} className="municipal-secondary-button">
                            Cancel
                        </button>
                        <button type="submit" disabled={versionForm.processing} className="municipal-primary-button">
                            Append Version
                        </button>
                    </div>
                </form>
            </Dialog>

            {/* Custodian Designations Dialog */}
            <Dialog
                open={showCustodians}
                onClose={() => setShowCustodians(false)}
                title="Designated Institutional Custodians"
                description="Grant or permanently revoke scoped institutional DMS custodian authority."
            >
                <div className="space-y-4 text-sm">
                    <form onSubmit={submitGrantCustodian} className="space-y-3 rounded-lg border border-[var(--border-default)] p-3">
                        <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                            Custodian Scope
                            <select
                                value={custodianForm.data.scope_type}
                                onChange={(e) => {
                                    custodianForm.setData('scope_type', e.target.value);
                                    custodianForm.setData('user_id', '');
                                }}
                                className="tcds-input mt-1"
                            >
                                {managed.abilities.can_designate_department_custodian && (
                                    <option value="department">Department Custodian</option>
                                )}
                                {managed.abilities.can_designate_municipal_custodian && (
                                    <option value="municipal">Municipal Custodian</option>
                                )}
                            </select>
                        </label>
                        <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                            Eligible Personnel
                            <select
                                required
                                value={custodianForm.data.user_id}
                                onChange={(e) => custodianForm.setData('user_id', e.target.value)}
                                className="tcds-input mt-1"
                            >
                                <option value="">Select active employee…</option>
                                {activeCandidates.map((c) => (
                                    <option key={c.user_id} value={c.user_id}>
                                        {c.name} ({c.email})
                                    </option>
                                ))}
                            </select>
                        </label>
                        {custodianForm.data.scope_type === 'municipal' && (
                            <label className="block text-xs font-semibold text-[var(--ink-secondary)]">
                                LGU Authorization Reference (Required)
                                <input
                                    type="text"
                                    required
                                    minLength={3}
                                    maxLength={255}
                                    value={custodianForm.data.authorization_reference}
                                    onChange={(e) => custodianForm.setData('authorization_reference', e.target.value)}
                                    className="tcds-input mt-1"
                                    placeholder="e.g., Office Order No. 2026-014"
                                />
                            </label>
                        )}
                        <div className="flex justify-end">
                            <button type="submit" disabled={custodianForm.processing} className="municipal-primary-button">
                                Designate Custodian
                            </button>
                        </div>
                    </form>

                    <div className="space-y-2">
                        <h3 className="text-xs font-bold uppercase tracking-wider text-[var(--ink-secondary)]">
                            Recorded Designations ({managed.custodians.length})
                        </h3>
                        {managed.custodians.length === 0 ? (
                            <p className="text-xs text-[var(--ink-secondary)]">No custodian designations recorded.</p>
                        ) : (
                            <ul className="max-h-56 space-y-1.5 overflow-y-auto text-xs">
                                {managed.custodians.map((record) => (
                                    <li
                                        key={record.id}
                                        className="flex items-center justify-between gap-2 rounded border border-[var(--border-subtle)] p-2"
                                    >
                                        <div>
                                            <p className="font-semibold text-[var(--ink-primary)]">
                                                {record.userName} ({record.scopeType})
                                            </p>
                                            <p className="text-[11px] text-[var(--ink-secondary)]">
                                                {record.revokedAt
                                                    ? `Revoked (${record.revocationReason ?? 'revoked'})`
                                                    : `Active · Granted ${record.grantedAt ? formatDatePH(record.grantedAt) : ''}`}
                                            </p>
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
                                                className="rounded border border-red-300 px-2 py-1 text-xs font-semibold text-red-700 hover:bg-red-50"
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

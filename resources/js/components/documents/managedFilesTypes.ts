export type ManagedCollectionItem = {
    id: number;
    publicId: string;
    scopeType: 'department' | 'municipal';
    departmentId: number | null;
    departmentName: string | null;
    departmentCode: string | null;
    name: string;
    description: string | null;
    defaultConfidentiality: string;
    archivedAt: string | null;
    archiveReason: string | null;
    canManage: boolean;
    canViewArchived: boolean;
};

export type ManagedFolderItem = {
    id: number;
    publicId: string;
    parentFolderId: number | null;
    name: string;
    depth: number;
    archivedAt: string | null;
    archiveReason?: string | null;
    updatedAt?: string | null;
};

export type ManagedBreadcrumbItem = {
    id: number;
    publicId: string;
    name: string;
};

export type ManagedVersionItem = {
    id?: number;
    publicId: string;
    versionNumber: number;
    originalName: string;
    mimeType: string;
    extension: string;
    sizeBytes: number;
    checksumSha256: string;
    changeSummary?: string | null;
    uploadedByName?: string | null;
    createdAt: string | null;
    downloadUrl: string;
    previewUrl?: string | null;
};

export type ManagedCollectionScope = 'department' | 'municipal';

export type ManagedEffectiveAudience = {
    scopeType: ManagedCollectionScope;
    confidentiality: string;
    badgeLabel: string;
    label: string;
    explanation: string;
    managersOnly: boolean;
    crossOfficeVisible: boolean;
};

export type ManagedDocumentItem = {
    id: number;
    publicId: string;
    collectionId: number;
    collectionScopeType?: ManagedCollectionScope;
    folderId: number | null;
    folderName: string | null;
    title: string;
    description: string | null;
    documentTypeCode: string | null;
    functionalClassificationCode: string | null;
    confidentiality: string;
    effectiveAudience?: ManagedEffectiveAudience;
    externalReference: string | null;
    thematicTags: string[];
    currentVersionNumber: number;
    ownerDepartment: {
        id: number;
        code: string | null;
        name: string;
    } | null;
    createdByName: string | null;
    archivedAt: string | null;
    archiveReason: string | null;
    updatedAt: string | null;
    currentVersion: ManagedVersionItem | null;
};

export type ManagedAuditItem = {
    id: number;
    action: string;
    description: string;
    actorName: string;
    createdAt: string | null;
};

export type ManagedDocumentDetail = Omit<ManagedDocumentItem, 'currentVersion'> & {
    archivedByName: string | null;
    createdAt: string | null;
    versions: ManagedVersionItem[];
    auditHistory: ManagedAuditItem[];
};

export type ManagedCustodianRecord = {
    id: number;
    userId: number;
    userName: string | null;
    userEmail: string | null;
    scopeType: 'department' | 'municipal';
    departmentCode: string | null;
    collectionName: string | null;
    authorizationReference: string | null;
    grantedByName: string | null;
    grantedAt: string | null;
    revokedAt: string | null;
    revokedByName: string | null;
    revocationReason: string | null;
    notes: string | null;
};

export type ManagedFilesAbilities = {
    enabled: boolean;
    eligible: boolean;
    can_create_department_collection: boolean;
    can_create_municipal_collection: boolean;
    can_designate_department_custodian: boolean;
    can_designate_municipal_custodian: boolean;
    office_id: number | null;
    office_code: string | null;
};

export type ManagedFilesFilters = {
    managed_scope?: 'department' | 'municipal' | null;
    collection: string | null;
    folder: string | null;
    managed_search: string;
    managed_view: 'list' | 'grid';
    managed_confidentiality: string;
    managed_document_type: string;
    managed_classification: string;
    include_archived: boolean;
    managed_document: string | null;
};

export type ManagedFilesWorkspaceData = {
    enabled: boolean;
    abilities: ManagedFilesAbilities;
    actorDepartment?: { id: number; code: string; name: string; shortName?: string | null } | null;
    activeScope?: 'department' | 'municipal' | null;
    defaultCollections?: { department: string | null; municipal: string | null };
    collections: ManagedCollectionItem[];
    selectedCollection: Omit<ManagedCollectionItem, 'departmentId' | 'archiveReason'> | null;
    selectedFolder: ManagedFolderItem | null;
    breadcrumbs: ManagedBreadcrumbItem[];
    folders: ManagedFolderItem[];
    allFolders: ManagedFolderItem[];
    documents: ManagedDocumentItem[];
    selectedDocument: ManagedDocumentDetail | null;
    custodians: ManagedCustodianRecord[];
    custodianCandidates: {
        department: Array<{ user_id: number; name: string; email: string; position: string | null }>;
        municipal: Array<{ user_id: number; name: string; email: string; department: string | null }>;
    };
    filters: ManagedFilesFilters;
    vocabularies: {
        confidentialities: string[];
        documentTypes: Record<string, string>;
        functionalClassifications: Record<string, string>;
        allowedExtensions: string[];
        maxUploadMb: number;
    };
};

export function formatByteSize(bytes: number): string {
    if (!Number.isFinite(bytes) || bytes < 0) {
        return '0 B';
    }
    if (bytes < 1024) {
        return `${bytes} B`;
    }
    if (bytes < 1024 * 1024) {
        return `${(bytes / 1024).toFixed(1)} KB`;
    }
    return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

export function describeEffectiveAudience(
    scopeType: ManagedCollectionScope,
    confidentiality: string,
    officeName?: string | null,
): ManagedEffectiveAudience {
    const office = officeName?.trim() || 'This Office';

    if (scopeType === 'municipal') {
        switch (confidentiality) {
            case 'public':
                return {
                    scopeType,
                    confidentiality,
                    badgeLabel: 'All Municipal Offices · Public',
                    label: 'All Municipal Offices — Public Municipal Reference',
                    explanation: 'Visible to all active employees across all municipal offices (list, preview, and download).',
                    managersOnly: false,
                    crossOfficeVisible: true,
                };
            case 'internal':
                return {
                    scopeType,
                    confidentiality,
                    badgeLabel: 'All Municipal Offices · Internal',
                    label: 'All Municipal Offices — Municipal Internal (Cross-Office)',
                    explanation:
                        'Visible to all active LGU employees across all municipal offices, including offices other than your own. Choose Restricted or Confidential to limit access to municipal managers, or upload in My Office to limit to one office.',
                    managersOnly: false,
                    crossOfficeVisible: true,
                };
            case 'restricted':
                return {
                    scopeType,
                    confidentiality,
                    badgeLabel: 'Municipal Managers Only · Restricted',
                    label: 'Municipal Document Managers Only — Restricted',
                    explanation:
                        'Visible only to designated municipal document managers. Regular employees and non-manager department heads cannot list, preview, or download this file.',
                    managersOnly: true,
                    crossOfficeVisible: false,
                };
            case 'confidential':
                return {
                    scopeType,
                    confidentiality,
                    badgeLabel: 'Municipal Managers Only · Confidential',
                    label: 'Municipal Document Managers Only — Strictly Confidential',
                    explanation:
                        'Strictly confidential. Visible only to designated municipal document managers. Regular employees and non-manager department heads cannot list, preview, or download this file.',
                    managersOnly: true,
                    crossOfficeVisible: false,
                };
            default:
                return {
                    scopeType,
                    confidentiality,
                    badgeLabel: `Municipal · ${confidentiality}`,
                    label: `Municipal — ${confidentiality}`,
                    explanation: 'Access follows municipal collection authorization rules.',
                    managersOnly: false,
                    crossOfficeVisible: true,
                };
        }
    }

    switch (confidentiality) {
        case 'public':
            return {
                scopeType,
                confidentiality,
                badgeLabel: `${office} Members · General`,
                label: `${office} Members — General (Office-Only, Not Shared Across Offices)`,
                explanation: `Visible to active employees of ${office} only. Employees from other offices cannot list, preview, or download files stored in a departmental drive.`,
                managersOnly: false,
                crossOfficeVisible: false,
            };
        case 'internal':
            return {
                scopeType,
                confidentiality,
                badgeLabel: `${office} Members · Internal`,
                label: `${office} Members — Office Internal`,
                explanation: `Visible to active employees of ${office} only. Employees from other offices cannot list, preview, or download this file.`,
                managersOnly: false,
                crossOfficeVisible: false,
            };
        case 'restricted':
            return {
                scopeType,
                confidentiality,
                badgeLabel: `${office} Managers Only · Restricted`,
                label: `${office} Head & Managers Only — Restricted`,
                explanation: `Visible only to the ${office} head and designated office document managers. Regular office staff and other offices cannot access this file.`,
                managersOnly: true,
                crossOfficeVisible: false,
            };
        case 'confidential':
            return {
                scopeType,
                confidentiality,
                badgeLabel: `${office} Managers Only · Confidential`,
                label: `${office} Head & Managers Only — Strictly Confidential`,
                explanation: `Strictly confidential. Visible only to the ${office} head and designated office document managers. Regular office staff and other offices cannot access this file.`,
                managersOnly: true,
                crossOfficeVisible: false,
            };
        default:
            return {
                scopeType,
                confidentiality,
                badgeLabel: `${office} · ${confidentiality}`,
                label: `${office} — ${confidentiality}`,
                explanation: `Access follows ${office} collection authorization rules.`,
                managersOnly: false,
                crossOfficeVisible: false,
            };
    }
}

export function formatConfidentialityLabel(
    value: string,
    scopeType: ManagedCollectionScope,
    officeName?: string | null,
): string {
    return describeEffectiveAudience(scopeType, value, officeName).badgeLabel;
}

export function buildManagedQueryParams(filters: Partial<ManagedFilesFilters>): Record<string, string> {
    const params: Record<string, string> = { mode: 'managed' };
    if (filters.managed_scope) params.managed_scope = filters.managed_scope;
    if (filters.collection) params.collection = filters.collection;
    if (filters.folder) params.folder = filters.folder;
    if (filters.managed_search) params.managed_search = filters.managed_search;
    if (filters.managed_view && filters.managed_view !== 'list') params.managed_view = filters.managed_view;
    if (filters.managed_confidentiality) params.managed_confidentiality = filters.managed_confidentiality;
    if (filters.managed_document_type) params.managed_document_type = filters.managed_document_type;
    if (filters.managed_classification) params.managed_classification = filters.managed_classification;
    if (filters.include_archived) params.include_archived = '1';
    if (filters.managed_document) params.managed_document = filters.managed_document;
    return params;
}

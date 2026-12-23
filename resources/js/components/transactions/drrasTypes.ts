export type DrrasInstitutionalHeader = {
    republic: string;
    province: string;
    municipality: string;
    officeName: string;
    officeShortName?: string | null;
    officeCode?: string | null;
    documentTitle: string;
};

export type DrrasIdentification = {
    systemReference: string;
    documentNo: string;
    sourceDocumentNo?: string | null;
    hasDistinctSourceDocumentNo: boolean;
    dateReceived?: string | null;
    dateReceivedHasTime?: boolean;
    dateReceivedNote?: string | null;
    senderLabel: string;
    senderIsExternal: boolean;
    contactInfo?: string | null;
    subject: string;
    description?: string | null;
    digitalAttachmentCount: number;
    physicalAttachmentsNote?: string | null;
    addresseeOffice: string;
    addresseeShortName?: string | null;
    addresseeCode?: string | null;
    assignedTo?: { name?: string | null; position?: string | null } | null;
    dueAt?: string | null;
    deadlineMode?: 'sla_default' | 'explicit' | 'none' | null;
    dueStatusText: string;
    priority: { value: string; label: string };
    classification: { value?: string | null; label: string };
};

export type DrrasPurposeOption = {
    key: string;
    label: string;
};

export type DrrasRoutingPurposes = {
    executableAction?: string | null;
    selected: string[];
    otherText?: string | null;
    options: DrrasPurposeOption[];
};

export type DrrasInOfficeAction = {
    id: number;
    action: string;
    status?: string | null;
    remarks?: string | null;
    actorName: string;
    actorInitials: string;
    actorPosition?: string | null;
    occurredAt?: string | null;
    evidenceCount: number;
};

export type DrrasRoutingRow = {
    id: number;
    from: string;
    receivedAt?: string | null;
    receivedAtHasTime?: boolean;
    to: string;
    releasedAt?: string | null;
    action: string;
    status?: string | null;
    remarks?: string | null;
    actorName: string;
    actorInitials: string;
    actorPosition?: string | null;
    evidenceCount: number;
    inOfficeActions: DrrasInOfficeAction[];
};

export type DrrasReviewEntry = {
    id: number;
    entryType: 'finding' | 'recommendation';
    entryNumber: number;
    content: string;
    proposedNextTarget?: string | null;
    actorName: string;
    actorPosition?: string | null;
    departmentName?: string | null;
    createdAt?: string | null;
    document?: { publicId: string; name: string } | null;
};

export type DrrasAttribution = {
    name: string;
    position?: string | null;
    office?: string | null;
    recordedAt?: string | null;
    actionLabel: string;
    remarks?: string | null;
};

export type DrrasDisposition = {
    prepared?: DrrasAttribution | null;
    reviewed?: DrrasAttribution | null;
    recommended?: DrrasAttribution | null;
    actionApproval: {
        approvedChecked: boolean;
        disapprovedChecked: boolean;
        notedChecked: boolean;
        dispositionLabel: string;
        decidedBy?: DrrasAttribution | null;
    };
    electronicAttributionNotice: string;
};

export type DrrasPayload = {
    institutionalHeader: DrrasInstitutionalHeader;
    identification: DrrasIdentification;
    routingPurposes: DrrasRoutingPurposes;
    routingRows: DrrasRoutingRow[];
    technicalReview: {
        findings: DrrasReviewEntry[];
        recommendations: DrrasReviewEntry[];
        hasEntries: boolean;
        linkableDocuments: { publicId: string; name: string }[];
    };
    disposition: DrrasDisposition;
};

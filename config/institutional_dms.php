<?php

declare(strict_types=1);

return [
    /*
     * Non-destructive feature switch for standalone institutional DMS mutations
     * (collections, folders, uploads, version additions, archive/restore, and
     * custodian assignments). Disabling preserves all stored collections,
     * folders, documents, immutable versions, and download read access.
     */
    'enabled' => filter_var(
        env('INSTITUTIONAL_DMS_ENABLED', true),
        FILTER_VALIDATE_BOOL,
    ),

    'disk' => 'institutional_documents',
    'max_upload_mb' => (int) env('DOCUMENT_MAX_UPLOAD_MB', 15),
    'max_folder_depth' => 12,
    'allowed_extensions' => [
        'pdf',
        'docx',
        'jpg',
        'jpeg',
        'png',
        'webp',
    ],

    'confidentialities' => [
        'public',
        'internal',
        'restricted',
        'confidential',
    ],

    /*
     * Optional metadata vocabularies reconciled with DRRAS Issue #93 and the
     * Data Manager's proposed MPDC functional records classification index.
     * Kept strictly distinct from confidentiality and reference identities;
     * no unapproved numbering, routing, signing, disposition, or retention
     * policies are activated.
     */
    'document_types' => [
        'LET' => 'Letter / Communication',
        'MEM' => 'Memorandum',
        'END' => 'Endorsement',
        'REQ' => 'Request Letter',
        'INV' => 'Invitation',
        'ADV' => 'Advisory',
        'REP' => 'Report',
        'CER' => 'Certification',
        'CLR' => 'Clearance',
        'PER' => 'Permit',
        'RES' => 'Resolution',
        'ORD' => 'Ordinance',
        'EXO' => 'Executive Order',
        'OFO' => 'Office Order',
        'PRP' => 'Project Proposal',
        'PLN' => 'Plans and Programs',
        'AGR' => 'MOA / MOU / Agreement',
        'CON' => 'Contract',
        'MIN' => 'Minutes of Meeting',
        'FIN' => 'Financial Document',
        'PRC' => 'Procurement Document',
        'APP' => 'Application',
        'COM' => 'Complaint / Grievance',
        'LEG' => 'Legal Document',
        'OTH' => 'Others',
    ],

    'functional_classifications' => [
        'ADM' => 'Administration and Office Management',
        'PLN' => 'Planning and Investment Programming',
        'ZON' => 'Zoning Administration',
        'LED' => 'Local Economic Development and Investment Promotion',
        'DAT' => 'Data, Research and Information Management',
        'DEV' => 'Program and Project Development, Implementation and Monitoring',
        'GOV' => 'Governance, Institutional Coordination and Partnerships',
    ],
];

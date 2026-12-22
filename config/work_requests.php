<?php

return [
    // No official/live identity or namespace is inferred from provisional
    // directory seeds. An unset N03 namespace disables Work Request closure.
    'n03_namespace_id' => env('WORK_REQUEST_N03_NAMESPACE_ID'),
    'n03_epoch' => env('WORK_REQUEST_N03_EPOCH', 0),

    'categories' => [
        'Planning & Development' => ['CLUP / Zoning', 'CDP', 'LDIP', 'AIP', 'Project Proposal', 'Project Monitoring', 'GIS / Mapping', 'CBMS / Data', 'Local Special Bodies', 'Technical Review', 'Development Permit', 'Planning Certification'],
        'Zoning / Land Use' => ['Locational Clearance', 'Zoning Certification', 'Development Permit', 'Reclassification', 'Rezoning', 'Variance / Exception', 'Site Inspection', 'Land Use Verification', 'Subdivision / Memorial Park Review', 'Quarry / Special Land Use Review'],
        'Procurement' => ['Purchase Request', 'PPMP', 'APP', 'RFQ', 'Purchase Order', 'Delivery', 'Inspection & Acceptance', 'Payment Processing', 'Procurement Status Follow-up'],
        'ICT / Digital Systems' => ['Technical Support', 'User Account', 'Password Reset', 'System Access', 'Portal Issue', 'Website Update', 'Network / Internet', 'Hardware', 'Software', 'Data Backup', 'Dashboard Request', 'System Enhancement'],
        'Other' => ['General Request', 'Document Preparation', 'Review / Evaluation', 'Coordination', 'Data Request', 'Report Preparation'],
    ],

    'actions' => ['For Information', 'For Review', 'For Comment', 'For Recommendation', 'For Approval', 'For Signature', 'For Compliance', 'For Appropriate Action', 'For Inspection', 'For Validation', 'For Certification', 'For Endorsement', 'For Processing', 'For Implementation', 'For Monitoring', 'For Filing / Record'],

    // Institutional priority presentation labels mapped from preserved machine values
    // (Decision A: normal/high/urgent remain stored unchanged with 5/3/1-day SLA).
    'priority_labels' => [
        'normal' => 'Routine',
        'high' => 'Urgent',
        'urgent' => 'Immediate',
    ],

    // Institutional DRRAS classification (routing direction, distinct from security confidentiality).
    'directions' => [
        'incoming' => 'Incoming',
        'internal' => 'Internal',
        'outgoing' => 'Outgoing',
    ],

    // Authoritative informational executable actions eligible for explicit no-deadline
    // opt-out (Decision B) and evidence-based "Noted" presentation on N03 closure (Decision D).
    'informational_actions' => [
        'For Information',
        'For Filing / Record',
    ],

    // Descriptive DRRAS routing purposes (multi-select checkboxes). Never confer
    // authorization or override executable workflow action/executive-approval rules.
    'routing_purposes' => [
        'for_information_file' => 'For information / file',
        'for_review_evaluation' => 'For review and evaluation',
        'for_comments_recommendation' => 'For comments / recommendation',
        'for_appropriate_action' => 'For appropriate action',
        'for_compliance' => 'For compliance',
        'for_signature_approval' => 'For signature / approval',
        'for_coordination' => 'For coordination',
        'return_to_sender' => 'Return to sender',
        'other' => 'Other',
    ],
];

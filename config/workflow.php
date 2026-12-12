<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Workflow definition
    |--------------------------------------------------------------------------
    |
    | This is the compatibility definition for the existing municipal routing
    | flow. Transaction-type overrides can progressively replace shared rules
    | without scattering office/state/SLA policy through controllers/services.
    |
    */

    'default' => [
        'initial_status' => 'submitted',

        'terminal_statuses' => [
            'approved',
            'disapproved',
            'closed',
        ],

        'transitions' => [
            'assign' => [
                'destination' => 'current',
                'requires_assignment' => true,
            ],
            'mark_review' => [
                'status' => 'for_review',
                'allowed_from' => ['submitted', 'returned', 'information_requested'],
                'destination' => 'current',
            ],
            'close' => [
                'status' => 'closed',
                'allowed_from' => ['for_review'],
                'destination' => 'current',
                'completes' => true,
            ],
            'forward' => [
                'status' => 'submitted',
                'destination' => 'target',
                'clear_assignment' => true,
                'refresh_received_at' => true,
            ],
            'send_to_mayor' => [
                'status' => 'for_approval',
                'allowed_from' => ['for_review'],
                'destination' => 'office',
                'office_code' => 'MAYOR',
                'clear_assignment' => true,
                'refresh_received_at' => true,
            ],
            'return_origin' => [
                'status' => 'returned',
                'destination' => 'origin',
                'clear_assignment' => true,
                'refresh_received_at' => true,
            ],
            'request_information' => [
                'status' => 'information_requested',
                'destination' => 'origin',
                'clear_assignment' => true,
                'refresh_received_at' => true,
            ],
            'approve' => [
                'status' => 'approved',
                'allowed_from' => ['for_approval'],
                'destination' => 'current',
                'completes' => true,
            ],
            'disapprove' => [
                'status' => 'disapproved',
                'allowed_from' => ['for_approval'],
                'destination' => 'current',
                'completes' => true,
            ],
        ],
    ],

    'types' => [
        // Provisional UAT0 D01 ordinary internal-request acceptance states & actions.
        // Kept scoped to internal_request so funding_request and Mayor approval flows
        // retain their canonical vocabulary and rules unchanged.
        'internal_request' => [
            'transitions' => [
                'close' => [
                    'status' => 'closed',
                    'allowed_from' => ['for_review', 'for_acceptance'],
                    'destination' => 'current',
                    'completes' => true,
                ],
                'submit_output' => [
                    'status' => 'for_acceptance',
                    'allowed_from' => ['for_review'],
                    'destination' => 'origin',
                    'clear_assignment' => true,
                    'refresh_received_at' => true,
                ],
                'return_for_revision' => [
                    'status' => 'returned',
                    'allowed_from' => ['for_acceptance'],
                    'destination' => 'target',
                    'clear_assignment' => true,
                    'refresh_received_at' => true,
                ],
            ],
        ],
    ],

    'origin_acceptance' => [
        // Provisional UAT0 D01 toggle: when true, receiving office submits completed
        // output (`submit_output` -> `for_acceptance` at origin) and authorized
        // originating-office head validates & closes via N03 custody (`close`) or
        // returns for revision (`return_for_revision` with required reason).
        // Reversal: set WORK_REQUEST_ORIGIN_ACCEPTANCE_ENABLED=false to stop new
        // `submit_output` transitions while keeping in-flight `for_acceptance` items
        // explicitly reconcilable by the originating-office head.
        'enabled' => filter_var(env('WORK_REQUEST_ORIGIN_ACCEPTANCE_ENABLED', false), FILTER_VALIDATE_BOOL),
    ],

    'sla' => [
        'priority_days' => [
            'normal' => 5,
            'high' => 3,
            'urgent' => 1,
        ],
    ],

    'reminders' => [
        // In-app reminders only; unapproved municipal reminder cadence, audience,
        // external delivery channels, and cross-office escalation remain configurable
        // or held pending validated Talibon LGU policy (LGU-08/10, MDR-04).
        'enabled' => filter_var(env('WORK_REQUEST_REMINDERS_ENABLED', true), FILTER_VALIDATE_BOOL),
        'due_soon_enabled' => filter_var(env('WORK_REQUEST_REMINDERS_DUE_SOON_ENABLED', true), FILTER_VALIDATE_BOOL),
        'overdue_enabled' => filter_var(env('WORK_REQUEST_REMINDERS_OVERDUE_ENABLED', true), FILTER_VALIDATE_BOOL),
        'due_soon_hours' => max(1, (int) env('WORK_REQUEST_REMINDERS_DUE_SOON_HOURS', 24)),
        'unassigned_audience' => (string) env('WORK_REQUEST_REMINDERS_UNASSIGNED_AUDIENCE', 'department_all'),
        'overdue_include_department_heads' => filter_var(
            env('WORK_REQUEST_REMINDERS_OVERDUE_INCLUDE_HEADS', true),
            FILTER_VALIDATE_BOOL,
        ),
    ],

    'executive_attention_office_codes' => [
        'MAYOR',
    ],
];

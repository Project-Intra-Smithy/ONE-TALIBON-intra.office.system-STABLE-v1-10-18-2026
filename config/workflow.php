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
        // Add transaction-type-specific transition overrides here.
    ],

    'sla' => [
        'priority_days' => [
            'normal' => 5,
            'high' => 3,
            'urgent' => 1,
        ],
    ],

    'reminders' => [
        // In-app reminders only; external delivery channels and cross-office
        // escalation remain held pending validated Talibon LGU policy (LGU-08/10).
        'enabled' => true,
        'due_soon_hours' => 24,
    ],

    'executive_attention_office_codes' => [
        'MAYOR',
    ],
];

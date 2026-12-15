<?php

return [
    'default' => env('FILESYSTEM_DISK', 'local'),
    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
        ],
        'documents' => [
            'driver' => 'local',
            'root' => storage_path('app/core-documents'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => true,
        ],
        'institutional_documents' => [
            'driver' => 'local',
            'root' => storage_path('app/institutional-documents'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => true,
        ],
        'plan_custody' => [
            'driver' => 'local',
            'root' => storage_path('app/plan-custody-quarantine'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => true,
        ],
        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
        ],
    ],
    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],
];

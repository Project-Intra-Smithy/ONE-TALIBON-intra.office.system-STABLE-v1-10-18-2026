<?php

declare(strict_types=1);

return [
    /*
     * Non-destructive feature switch for manual Calendar CRUD and delegation
     * management. Disabling preserves all stored manual and generated events
     * as read-only in the Calendar workspace.
     */
    'manual_management_enabled' => filter_var(
        env('CALENDAR_MANUAL_MANAGEMENT_ENABLED', true),
        FILTER_VALIDATE_BOOL,
    ),
];

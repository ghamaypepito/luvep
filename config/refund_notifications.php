<?php

return [
    'enabled' => rtrim((string) env('APP_URL'), '/') === 'https://luvep.com' && env('REFUND_NOTIFICATIONS_ENABLED', true),
    'to' => 'dev@dimmigration.co',
    'cc' => ['eireen@dimmigration.co', 'finance@luvep.com', 'dinah@luvep.com'],
];

<?php

return [
    'mail' => [
        'address' => env('ACCOMMODATION_MAIL_ADDRESS', 'janille@janilles.me'),
        'name' => env('ACCOMMODATION_MAIL_NAME', 'Exalt'),
    ],
    'payment_schedule_editors' => [
        'exaltinfo@luvep.com',
        'alane@ferdzservices.com',
        'janille@janilles.me',
    ],
    'shared_dtr_members' => [
        env('ACCOMMODATION_SHARED_DTR_JANILLE_ID'),
        env('ACCOMMODATION_SHARED_DTR_ALAINE_ID'),
    ],
];

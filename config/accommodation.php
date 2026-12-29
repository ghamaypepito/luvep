<?php

return [
    'mail' => [
        'staff_copy' => env('ACCOMMODATION_MAIL_STAFF_COPY', 'janille@janilles.me'),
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

<?php

return [
    'ui_enabled' => env('EP_AGENT_UI_ENABLED', false),
    'pilot_admins' => env('EP_AGENT_PILOT_ADMINS', false),
    'pilot_user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('EP_AGENT_PILOT_USERS', ''))), fn ($id) => $id > 0)),
    'enabled' => env('EP_AGENT_ENABLED', false),
    'paid_enabled' => env('EP_AGENT_OPENAI_ENABLED', false),
    // Standard USD microdollars per million tokens. Keep prior versions for reconciliation.
    'price_versions' => [
        'gpt-5.4-mini-2026-03-17-standard' => [
            'provider' => 'openai', 'model' => 'gpt-5.4-mini-2026-03-17',
            'rates_per_million' => ['input_tokens' => 750000, 'output_tokens' => 4500000,
                'cached_read_tokens' => 75000, 'cached_write_tokens' => 0, 'tool_units' => 0],
        ],
    ],
    'portals' => ['education', 'immigration'],
];

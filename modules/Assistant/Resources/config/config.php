<?php

return [
    // Kill switch.
    'enabled' => (bool) env('ASSISTANT_ENABLED', false),

    // Company ids or domains that have the assistant, separated by commas. "*" = every company.
    'companies' => array_values(array_filter(array_map('trim', explode(',', (string) env('ASSISTANT_COMPANIES', ''))))),

    // Shared with the assistant service (services/assistant). Both sides refuse to work without it.
    'service_secret' => env('ASSISTANT_SERVICE_SECRET'),

    // "local": the model runs on our server, no data leaves it. "anthropic": Claude API.
    'provider' => env('ASSISTANT_PROVIDER', 'local'),

    // Changes that can be made from the chat, by tool name, separated by commas. "*" = all.
    'writes' => array_values(array_filter(array_map('trim', explode(',', (string) env('ASSISTANT_WRITES', ''))))),
    'action_ttl_seconds' => 600,

    // Files that fill employees' profiles.
    'import' => [
        'max_files' => 15,
        'max_kilobytes' => 30 * 1024,
        'max_employees' => 100,
        // The model reads a page in about a minute, and a folder has several.
        'ttl_seconds' => 1800,
        'review_seconds' => 3600,
        // A request is stopped after 30 seconds, and checking everything again is a part of it.
        'save_seconds' => 12,
    ],

    'turn_ttl_seconds' => (int) env('ASSISTANT_TURN_TTL', 300),
    'max_steps' => 8,
    'max_rows' => 20,
    'history_messages' => 5,
    'history_characters' => 250,

    'daily_turns_per_user' => (int) env('ASSISTANT_DAILY_TURNS_PER_USER', 30),
    'monthly_cost_limit_usd' => (float) env('ASSISTANT_MONTHLY_COST_LIMIT_USD', 100),
];

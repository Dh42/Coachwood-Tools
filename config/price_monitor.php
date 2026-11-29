<?php

return [

    // 'scrape' (live Amazon.ca) or 'demo' (deterministic fake prices, for
    // testing/demoing without hitting Amazon) — mirrors the legacy tool's
    // PRICE_PROVIDER constant.
    'provider' => env('PRICE_MONITOR_PROVIDER', 'scrape'),

    'discount_threshold' => 0.10,      // matches the dashboard's "orange" threshold
    'scrape_concurrency' => 4,         // parallel page fetches per wave
    'scrape_delay_ms' => 400,          // pause between waves
    'scrape_timeout' => 25,            // seconds per page

    'max_runtime_seconds' => 1500,     // 25 min self-imposed cap per invocation — well under the 2h cron interval
    'bot_check_streak_limit' => 5,     // this many consecutive blocked pages in one invocation => assume banned, stop
    'cookie_max_age_hours' => 12,      // re-fetch a province's guest-location cookie after this long

];

<?php

/*
 * Control Centre (Phase 4, batch 1). Thresholds live in exception_params
 * (versioned); only the digest's recipients are here. The digest's time is
 * its scheduled task (Admin > Scheduler, 07:30 Toronto).
 */
return [
    // Comma-separated. Empty: every active admin (decision 2026-12-01).
    'digest_to' => env('CONTROL_CENTRE_DIGEST_TO', ''),
];

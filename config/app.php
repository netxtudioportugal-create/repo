<?php

/*
 * Merged over Laravel's default app config. Only the time zone is set here.
 *
 * Record times are stored in UTC, always. The value is fixed on purpose: it is
 * not read from APP_TIMEZONE or from the server's time zone, so no environment
 * setting can move it. Staff pages convert to a display zone when they show a
 * time (App\Support\AuditTime); stored values never change zone.
 */
return [
    'timezone' => 'UTC',
];

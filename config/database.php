<?php

/*
 * Laravel's default database config, with the session time zone pinned to UTC
 * on every connection, so a database default (CURRENT_TIMESTAMP) records the
 * same time as the app does, whatever time zone the database server runs in.
 * Everything else (DB_* settings) stays exactly as Laravel reads it.
 */
$config = require base_path('vendor/laravel/framework/config/database.php');

$config['connections']['pgsql']['timezone'] = 'UTC';
// MySQL only knows zone names when its time zone tables are loaded; the offset always works.
$config['connections']['mysql']['timezone'] = '+00:00';
$config['connections']['mariadb']['timezone'] = '+00:00';
// SQLite has no session time zone: CURRENT_TIMESTAMP is always UTC.

return $config;

<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Dry run, read-only: lists record times that look stored in the wrong zone.
 *
 * Rows get ids in the order they are written, so their record times should rise
 * with the id. A row whose time is earlier than a row written before it (by more
 * than the tolerance), or later than now, is listed with its stored UTC time and
 * the time it would be if it had been saved in Cape Verde time as if it were UTC
 * (CVT = UTC-1, so the real UTC time is one hour later).
 *
 * Nothing is changed. A correction, if one is ever needed, goes in as a
 * migration with a history entry (who, when, why), after a backup.
 */
class CheckRecordTimes extends Command
{
    protected $signature = 'records:time-check {--tolerance=60 : Seconds a time may run backwards before it is listed}';

    protected $description = 'Dry run: list record times that look saved in the wrong time zone (read-only)';

    /** Tables with a serial id and a server record time. */
    private const TABLES = [
        'item_status_changes' => 'created_at',
        'item_versions' => 'created_at',
        'ip_clearances' => 'created_at',
        'fairness_reviews' => 'created_at',
        'ip_review_exports' => 'created_at',
        'ip_clearance_notes' => 'created_at',
        'staff_access_changes' => 'created_at',
        'responses' => 'created_at',
        // session_items is left out: its ids are given when a session starts, and
        // items are answered later in any order, so its times do not follow ids.
    ];

    public function handle(): int
    {
        $driver = DB::connection()->getDriverName();
        $this->line('Dry run: nothing is changed.');
        $this->line('app time zone: '.config('app.timezone').', PHP: '.date_default_timezone_get());
        $this->line('database: '.$driver.($driver === 'pgsql' ? ', session time zone '.DB::selectOne('show timezone')->TimeZone : ''));

        $tolerance = max(0, (int) $this->option('tolerance'));
        $now = CarbonImmutable::now('UTC')->addSeconds($tolerance);
        $rows = [];
        $counted = 0;

        foreach (self::TABLES as $table => $column) {
            $latest = null;
            foreach (DB::table($table)->whereNotNull($column)->orderBy('id')->select('id', $column)->cursor() as $row) {
                $counted++;
                $at = CarbonImmutable::parse($row->{$column}, 'UTC');
                $reason = null;
                if ($latest !== null && $at->lt($latest->subSeconds($tolerance))) {
                    $reason = 'earlier than a row written before it ('.$latest->format('Y-m-d H:i:s').')';
                } elseif ($at->gt($now)) {
                    $reason = 'in the future';
                }
                if ($reason) {
                    $rows[] = [$table, $row->id, $column, $at->format('Y-m-d H:i:s').' UTC', $at->addHour()->format('Y-m-d H:i:s').' UTC', $reason];
                }
                $latest = $latest === null || $at->gt($latest) ? $at : $latest;
            }
        }

        $this->line("{$counted} record times checked.");
        if (! $rows) {
            $this->info('No record time looks out of place. Nothing to correct.');

            return self::SUCCESS;
        }

        $this->warn(count($rows).' record time(s) look out of place:');
        $this->table(['table', 'id', 'column', 'stored', 'if saved in CVT as UTC', 'why listed'], $rows);
        $this->line('Check each one before any correction. Back up first; correct only with a migration that records who, when and why.');

        return self::SUCCESS;
    }
}

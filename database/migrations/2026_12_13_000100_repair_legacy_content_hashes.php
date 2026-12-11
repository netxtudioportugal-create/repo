<?php

use App\Support\LegacyContentHash;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * F-04-001 kept the content_hash written by the original importer in
     * October (text unchanged since), so the IP export showed
     * content_hash_matches_text = NO. See App\Support\LegacyContentHash.
     */
    public function up(): void
    {
        $report = LegacyContentHash::repair();

        Log::info('Legacy content hashes moved to the current formula', $report);
        if (app()->runningInConsole()) {
            echo '  repaired: '.(implode(', ', $report['repaired']) ?: 'none').'; left for review: '.(implode(', ', $report['left']) ?: 'none').PHP_EOL;
        }
    }

    public function down(): void
    {
        // The old hash format is not restored.
    }
};

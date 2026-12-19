<?php

namespace App\Console\Commands;

use App\Services\IpReviewExport;
use Illuminate\Console\Command;

/** Console version of the admin "Export for IP review" button. Read only on items; the export itself is logged. */
class ExportForIpReview extends Command
{
    protected $signature = 'items:export-ip
        {--domains=F,A,B,C : Domains to export, comma separated}
        {--path= : CSV file to write (default: storage/app/exports/<file name>)}
        {--stdout : Print the CSV instead of writing a file}';

    protected $description = 'Export the items in use (not retired) for IP review, with the staging content hash and a recomputable text hash per item.';

    public function handle(IpReviewExport $export): int
    {
        $result = $export->build(explode(',', (string) $this->option('domains')));

        if ($this->option('stdout')) {
            $this->getOutput()->write($result['csv']);

            return $result['mismatch'] ? self::FAILURE : self::SUCCESS;
        }

        $path = $this->option('path') ?: storage_path('app/exports/'.$result['filename']);
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, $result['csv']);

        $this->info($result['count'].' item(s) exported to '.$path.' ('.collect($result['by_domain'])->map(fn ($n, $d) => "{$d} {$n}")->join(', ').').');
        $this->line('IP clearance on current master: '.collect($result['ip'])->map(fn ($n, $k) => "{$k} {$n}")->join(', ').'.');
        $result['mismatch']
            ? $this->error('content_hash does not match the stored text for: '.implode(', ', $result['mismatch']).'.')
            : $this->line('content_hash matches the stored text for every item.');

        return $result['mismatch'] ? self::FAILURE : self::SUCCESS;
    }
}

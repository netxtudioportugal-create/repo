<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\IpReviewExport;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/** Console version of the admin "Export for IP review" button. Read only on items; the export itself is logged. */
class ExportForIpReview extends Command
{
    protected $signature = 'items:export-ip
        {--domains=F,A,B,C : Domains to export, comma separated}
        {--path= : CSV file to write (default: storage/app/exports/<file name>)}
        {--stdout : Print the CSV instead of writing a file}
        {--by= : Email of the admin account exporting (required; the export is logged under its name)}';

    protected $description = 'Export the items in use (not retired) for IP review, with the staging content hash and a recomputable text hash per item.';

    public function handle(IpReviewExport $export): int
    {
        $admin = User::where('email', (string) $this->option('by'))->first();
        if (! $admin) {
            $this->error('Give the email of an admin account with --by=. Nothing was exported.');

            return self::FAILURE;
        }
        try {
            $result = $export->build(explode(',', (string) $this->option('domains')), $admin);
        } catch (ValidationException $e) {
            $this->error(implode(' ', $e->validator->errors()->all()));

            return self::FAILURE;
        }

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

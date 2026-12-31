<?php

namespace App\Services;

use App\Models\BcbaApproval;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records BCBA content approvals from the signed lock or approve-and-lock
 * forms, keeping who decided (as on the form) apart from who recorded it.
 *
 * - The text_sha256 on the row must be the text in staging, and a
 *   full_record_v1 fingerprint, where the form prints one, must be the one in
 *   the English lock note. Otherwise nothing is written.
 * - decided_by and the recorder must be people's names; the recorder is an
 *   admin account.
 * - Re-running changes nothing. Item status, text, fairness and IP untouched.
 * - All or nothing; a dry run reports and writes nothing.
 */
class BcbaApprovals
{
    public function record(array $data, bool $dryRun = false, ?string $source = null, ?User $recorder = null): array
    {
        if (! $recorder || ! $recorder->hasRole('admin') || $recorder->isReadOnly() || ! $recorder->hasPersonalName()) {
            throw ValidationException::withMessages(['by' => "BCBA approvals are recorded under an admin account with a person's full name: give it with --by=<email>."]);
        }
        $rows = $this->rows($data);
        $report = ['recorded' => [], 'unchanged' => [], 'untouched' => true];
        $errors = [];

        try {
            DB::transaction(function () use ($rows, $dryRun, $source, $recorder, &$report, &$errors) {
                $before = $this->untouched();
                foreach ($rows as $row) {
                    $code = $row['item_code'];
                    $item = Item::where('code', $code)->with('translations')->first();
                    if (! $item) {
                        $errors[$code][] = 'Not in staging.';

                        continue;
                    }
                    $text = (string) $item->textSha256();
                    if (! hash_equals($row['text_sha256'], $text)) {
                        $errors[$code][] = "The text in staging has text_sha256 {$text}, the form approved {$row['text_sha256']}. Nothing was written.";

                        continue;
                    }
                    $notes = (string) $item->translations->firstWhere('locale', config('examprep.fallback_locale'))?->language_notes;
                    if (! empty($row['full_record_v1']) && ! str_contains($notes, $row['full_record_v1'])) {
                        $errors[$code][] = "The fingerprint {$row['full_record_v1']} on the form is not the one in the English lock note. Nothing was written.";

                        continue;
                    }
                    $values = [
                        'english_version' => $row['english_version'], 'text_sha256' => $text, 'full_record_v1' => $row['full_record_v1'] ?? null,
                        'reference' => $row['reference'], 'signed_on' => $row['signed_on'], 'decided_by' => $row['decided_by'],
                    ];
                    $existing = BcbaApproval::where(['item_id' => $item->id, 'text_sha256' => $text, 'reference' => $row['reference']])->first();
                    if ($existing) {
                        $report['unchanged'][] = $code;

                        continue;
                    }
                    BcbaApproval::create($values + [
                        'item_id' => $item->id, 'master_version' => $item->master_version,
                        'recorded_by' => $recorder->id, 'recorded_by_name' => $recorder->name, 'recorded_from' => $source,
                    ]);
                    $report['recorded'][] = "{$code} {$row['english_version']}: {$row['reference']}, signed {$row['signed_on']}, decided by {$row['decided_by']}; recorded by {$recorder->name}";
                }
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }
                $report['untouched'] = $before === $this->untouched();
                if (! $report['untouched']) {
                    throw new \RuntimeException('Items or language records changed. Nothing was written.');
                }
                if ($dryRun) {
                    throw new BcbaApprovalsDryRun;
                }
            });
        } catch (BcbaApprovalsDryRun) {
            // dry run: nothing written, report kept
        }

        return $report;
    }

    private function rows(array $data): array
    {
        $errors = [];
        foreach ($data['approvals'] ?? [] as $i => $row) {
            $where = "approvals.{$i}";
            if (empty($row['item_code']) || empty($row['english_version']) || empty($row['reference']) || empty($row['signed_on'])) {
                $errors[$where][] = 'Each row needs item_code, english_version, reference and signed_on.';
            }
            if (! preg_match('/^[0-9a-f]{64}$/', (string) ($row['text_sha256'] ?? ''))) {
                $errors[$where][] = 'Give the full text_sha256 (64 hex) of the approved text.';
            }
            if (! empty($row['full_record_v1']) && ! preg_match('/^[0-9a-f]{64}$/', $row['full_record_v1'])) {
                $errors[$where][] = 'full_record_v1, where given, is the full fingerprint (64 hex).';
            }
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($row['signed_on'] ?? ''));
            if (! $date || $date->format('Y-m-d') !== ($row['signed_on'] ?? null)) {
                $errors[$where][] = 'signed_on must be a real date written as YYYY-MM-DD.';
            }
            if (! User::isPersonalName((string) ($row['decided_by'] ?? ''))) {
                $errors[$where][] = 'decided_by must be the full name of who signed the form.';
            }
        }
        if (empty($data['approvals'])) {
            $errors['approvals'][] = 'No approvals in the file.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $data['approvals'];
    }

    private function untouched(): string
    {
        return hash('sha256', DB::table('items')->orderBy('id')->get()->toJson().DB::table('item_translations')->orderBy('id')->get()->toJson()
            .DB::table('fairness_reviews')->orderBy('id')->get()->toJson().DB::table('ip_clearances')->orderBy('id')->get()->toJson());
    }
}

final class BcbaApprovalsDryRun extends \RuntimeException {}

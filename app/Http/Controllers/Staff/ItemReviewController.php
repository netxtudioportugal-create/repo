<?php

namespace App\Http\Controllers\Staff;

use App\Enums\ItemStatus;
use App\Enums\LanguageStatus;
use App\Http\Controllers\Controller;
use App\Models\Domain;
use App\Models\Item;
use App\Models\ItemTranslation;
use App\Models\PracticeSession;
use App\Models\SessionItem;
use App\Services\OptionOrder;
use App\Services\ItemWorkflow;
use App\Services\LanguageReview;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\Rule;

class ItemReviewController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('status');

        $items = Item::with('domain', 'task', 'translations:id,item_id,locale,version,language_status')
            ->when($status, fn ($q) => $q->where('status', $status))
            ->join('domains', 'domains.id', '=', 'items.domain_id')
            ->orderBy('domains.sort')->orderBy('items.code')
            ->select('items.*')->get();

        $counts = Item::selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        $exports = $request->user()->hasRole('admin') && ! $request->user()->isReadOnly()
            ? \Illuminate\Support\Facades\DB::table('ip_review_exports')->latest('id')->limit(5)->get()
            : collect();

        return view('staff.items.index', [
            'exports' => $exports,
            'items' => $items,
            'counts' => $counts,
            'status' => $status,
            'domains' => Domain::orderBy('sort')->get(),
        ]);
    }

    public function show(Item $item)
    {
        $item->load('domain', 'task', 'translations', 'versions', 'statusChanges.user', 'fairnessReviews', 'ipClearances.notes.recorderNotes', 'ipClearances.recorderNotes', 'sourceRevisions', 'carryOvers.recorderNotes', 'carryOvers.laterReference');

        return view('staff.items.show', ['item' => $item, 'key' => $item->getAttribute('key')]);
    }

    /**
     * The candidate screen for one item, in any locale, before or after an
     * answer is checked. Rendered from unsaved models: nothing is written.
     */
    public function preview(Request $request, Item $item)
    {
        $locales = array_keys(config('examprep.locales'));
        $locale = in_array($request->query('locale'), $locales, true) ? $request->query('locale') : app()->getLocale();
        App::setLocale($locale);

        $item->load('domain', 'task', 'translations');
        $reveal = $request->boolean('reveal');

        $session = new PracticeSession(['mode' => 'domain', 'is_staff_test' => true]);
        $si = new SessionItem([
            'item_version' => $item->version,
            'position' => 1,
            'option_order' => OptionOrder::for('preview|'.$item->code),
        ]);
        $si->setRelation('item', $item);
        [$content, $fallback] = $item->contentFor($locale);

        return view('practice.question', [
            'mode' => 'preview',
            'session' => $session,
            'si' => $si,
            'item' => $item,
            'content' => $content,
            'fallback' => $fallback,
            'revealed' => $reveal,
            'key' => $reveal ? $item->getAttribute('key') : null,
            'index' => 1,
            'count' => 1,
            'staffView' => true,
            'previewLocale' => $locale,
        ]);
    }

    public function transition(Request $request, Item $item, ItemWorkflow $workflow)
    {
        $data = $request->validate([
            'direction' => ['required', Rule::in(['forward', 'draft', 'retire'])],
            'note' => ['nullable', 'string', 'max:2000'],
            'version' => ['required', 'integer'],
        ]);

        // Reviewers sign off on the exact version they read.
        if ((int) $data['version'] !== $item->version) {
            return back()->withErrors(['status' => 'This item changed while you were reviewing it. Read the new version first.']);
        }

        match ($data['direction']) {
            'forward' => $workflow->advance($item, $request->user(), $data['note'] ?? null),
            'draft' => $workflow->returnToDraft($item, $request->user(), $data['note'] ?? ''),
            'retire' => $workflow->retire($item, $request->user(), $data['note'] ?? ''),
        };

        return redirect()->route('staff.items.show', $item)
            ->with('status', "{$item->code} is now: ".$item->fresh()->status->label());
    }

    /** An admin's IP clearance decision on the item's current master. */
    public function ipClearance(Request $request, Item $item, ItemWorkflow $workflow)
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(\App\Models\IpClearance::DECISIONS)],
            'reference' => ['required', 'string', 'max:255'],
            'decided_by' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
            'version' => ['required', 'integer'],
        ]);

        if ((int) $data['version'] !== $item->version) {
            return back()->withErrors(['status' => 'This item changed while you were reading it. Read the new version first.']);
        }

        $workflow->recordIpClearance($item, $request->user(), $data['decision'], $data['reference'], $data['note'] ?? null, $data['decided_by'] ?? null);

        return redirect()->route('staff.items.show', $item)->with('status', "{$item->code}: IP clearance {$data['decision']} recorded.");
    }

    /**
     * Admin only: downloads the IP review export (CSV) of the items in use of the
     * chosen domains. Every download is logged with who, when and the file hash.
     */
    public function exportIp(Request $request, \App\Services\IpReviewExport $export)
    {
        $user = $request->user();
        abort_unless($user->hasRole('admin') && ! $user->isReadOnly(), 403, 'Only admin can export items for IP review.');

        $data = $request->validate([
            'domains' => ['required', 'array', 'min:1'],
            'domains.*' => [Rule::in(\App\Services\IpReviewExport::DOMAINS)],
        ]);

        $result = $export->build($data['domains'], $user, 'web');

        return response($result['csv'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$result['filename'].'"',
            'Cache-Control' => 'no-store, private',
            'X-Items-Exported' => (string) $result['count'],
            'X-Content-Hashes-Match' => $result['mismatch'] ? 'no' : 'yes',
        ]);
    }

    /** Voids an IP clearance entry recorded in error (admin). */
    public function voidIpClearance(Request $request, Item $item, int $entry, ItemWorkflow $workflow)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $record = \App\Models\IpClearance::where('item_id', $item->id)->findOrFail($entry);

        $workflow->voidIpClearance($record, $request->user(), $data['reason']);

        return redirect()->route('staff.items.show', $item)->with('status', "{$item->code}: IP clearance entry {$entry} voided.");
    }

    /** A language reviewer's decision on the current record of one locale. */
    public function language(Request $request, Item $item, LanguageReview $review)
    {
        $data = $request->validate([
            'record' => ['required', 'integer'],
            'language_status' => ['required', Rule::in(LanguageStatus::settable())],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $record = ItemTranslation::where('item_id', $item->id)->findOrFail($data['record']);
        $review->decide($record, $request->user(), LanguageStatus::from($data['language_status']), $data['notes'] ?? null);

        return redirect()->route('staff.items.show', $item)
            ->with('status', "{$item->code} {$record->locale} v{$record->version} is now: ".$record->language_status->label());
    }
}

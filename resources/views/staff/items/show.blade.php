@extends('layouts.app')

@section('title', $item->code)
@section('appClass', 'wide')

@php
    $step = $item->status->forward();
    $user = auth()->user();
    $locales = config('examprep.locales');
@endphp

@section('content')
    <p><a href="{{ route('staff.items.index') }}">All items</a></p>
    <h1>{{ $item->code }} <span class="pill {{ $item->status->value }}" style="vertical-align:middle">{{ $item->status->label() }}</span></h1>
    <p class="muted">
        Master version {{ $item->master_version }} (content revision {{ $item->version }}).
        Domain {{ $item->domain->code }} ({{ $item->domain->name('en-US') }}).
        Task {{ $item->task ? $item->task->code.' ('.$item->task->label('en-US').')' : 'not mapped yet' }}.
        @if ($item->source_ref) Source: {{ $item->authority_source ?? 'RBT Ethics Code (2.0)' }}, {{ $item->source_ref }}@if ($item->source_checked_on), checked {{ $item->source_checked_on->toDateString() }}@endif. @endif
        Keyed option: <span class="keyed">{{ $key }}</span>.
        @php $bcba = $item->bcbaApproval(); @endphp
        BCBA content review: {{ $bcba ? "approved, English {$bcba['label']}, {$bcba['approved_on']} ({$bcba['reference']}); "
            .($bcba['explicit'] ? "decided by {$bcba['decided_by']}; recorded by {$bcba['recorded_by']}, {$bcba['recorded_on']}; approved text_sha256 is this text" : 'decided by: not recorded (read from the lock note; the text hash in the note matches this text)')
            : (in_array($item->status->value, ['draft', 'bcba_review'], true) ? 'pending (no signed record for this text)' : 'done') }}.
        @if ($bcba && $bcba['notes'])
            @foreach ($bcba['notes'] as $note)<br>Note on the record: {{ $note }}@endforeach
        @endif
        @if ($item->target_misconception) Target misconception: {{ $item->target_misconception }}. @endif
    </p>
    <p class="muted small">
        @if ($item->key_concept) {{ $item->key_concept }}. @endif
        @if ($item->question_type) Type: {{ $item->question_type }}. @endif
        @if ($item->difficulty_author) Author difficulty: {{ $item->difficulty_author }}. @endif
        @if ($item->is_rule_dependent) Rule dependent; re-verify every {{ $item->cadence_months }} months. @endif
        IP clearance: {{ $item->ip_clearance }}.
        @if ($item->source_review_hold) Source review hold. @endif
    </p>

    <p class="row">
        <a class="btn ghost" href="{{ route('staff.items.preview', $item) }}">Preview candidate screen</a>
        <a class="btn ghost" href="{{ route('staff.items.preview', [$item, 'reveal' => 1]) }}">Preview answer screen</a>
    </p>

    <section class="card">
        <h2>Review decision</h2>
        @if ($user->isReadOnly())
            <p class="muted">Read-only access. You can see this item, its status and versions, but not change them.</p>
        @elseif ($step)
            <form method="POST" action="{{ route('staff.items.transition', $item) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $item->version }}">
                <label class="field"><span>Note (required when sending back or retiring)</span><textarea name="note">{{ old('note') }}</textarea></label>
                <div class="row">
                    @if ($user->hasRole($step[1]))
                        <button class="btn" name="direction" value="forward">{{ $step[2] }} (v{{ $item->version }})</button>
                    @else
                        <p class="muted small">The next step needs the {{ str_replace('_', ' ', $step[1]) }} role.</p>
                    @endif
                    @if ($item->status->canReturnToDraft() && $user->takesReviewSteps())
                        <button class="btn ghost" name="direction" value="draft">Send back to draft</button>
                    @endif
                    @if ($user->hasRole('admin') && $step[0] !== \App\Enums\ItemStatus::Retired)
                        <button class="btn ghost" name="direction" value="retire">Retire item</button>
                    @endif
                </div>
            </form>
        @else
            <p class="muted">Retired items have no further step.</p>
        @endif
    </section>

    <div class="tr-grid">
        @foreach ($locales as $code => $meta)
            @php
                $records = $item->translations->where('locale', $code)->sortByDesc('version')->values();
                $t = $records->first();
                $isMaster = $code === config('examprep.fallback_locale');
            @endphp
            <section class="card" lang="{{ $meta['html'] }}">
                <h2>
                    {{ $meta['name'] }} <span class="muted small">{{ $code }}</span>
                    @if ($t && ! $isMaster)<span class="pill {{ $t->language_status->value }}">{{ $t->language_status->label() }}</span>@endif
                </h2>
                @if ($t)
                    @unless ($isMaster)
                        <p class="muted small" lang="en">
                            Version {{ $t->version }}, made from master version {{ $t->source_master_version }}.
                            @if ($t->language_reviewer) Reviewer: {{ $t->language_reviewer }}@if ($t->language_reviewed_on), {{ $t->language_reviewed_on->toDateString() }}@endif. @endif
                            @if ($t->isStale()) Candidates see English until an updated translation is imported. @endif
                            @if ($t->language_notes)<br>{{ $t->language_notes }}@endif
                        </p>
                    @endunless
                    @if ($t->isRationaleOnly())
                        <p class="muted small" lang="en">Rationales only (Mirror Mode): candidates see the English question and options, and these rationales.</p>
                    @else
                        <p>{{ $t->stem }}</p>
                        <ol type="A">
                            @foreach ($t->options as $label => $text)
                                <li @class(['keyed' => $label === $key])>{{ $text }}</li>
                            @endforeach
                        </ol>
                    @endif
                    <p class="small"><strong>Rationale{{ $t->isRationaleOnly() ? ' ('.$key.')' : '' }}.</strong> {{ $t->rationale }}</p>
                    @foreach ($t->option_rationales ?? [] as $label => $why)
                        <p class="small"><strong>{{ $label }}.</strong> {{ $why }}</p>
                    @endforeach

                    @if (! $isMaster && ! $t->isStale() && $user->reviewsLocale($t->locale))
                        <form method="POST" action="{{ route('staff.items.language', $item) }}" lang="en">
                            @csrf
                            <input type="hidden" name="record" value="{{ $t->id }}">
                            <label class="field"><span>Language review note</span><textarea name="notes"></textarea></label>
                            <div class="row">
                                @foreach (\App\Enums\LanguageStatus::settable() as $value)
                                    @if ($value !== $t->language_status->value)
                                        <button class="btn ghost" name="language_status" value="{{ $value }}">Set {{ str_replace('_', ' ', $value) }}</button>
                                    @endif
                                @endforeach
                            </div>
                        </form>
                    @endif

                    @if ($records->count() > 1)
                        <p class="muted small" lang="en">
                            Earlier versions:
                            @foreach ($records->slice(1) as $old)
                                v{{ $old->version }} ({{ $old->language_status?->label() }}, master version {{ $old->source_master_version }})@if (! $loop->last), @endif
                            @endforeach
                        </p>
                    @endif
                @else
                    <p class="muted">Translation pending. Candidates see English.</p>
                @endif
            </section>
        @endforeach
    </div>

    <section class="card" style="margin-top:14px">
        <h2>IP clearance</h2>
        @php $currentIp = $item->currentIpClearance(); @endphp
        @if ($currentIp)
            <p><span class="pill {{ $currentIp->decision === 'cleared' ? 'approved' : 'stale' }}">Current master (master version {{ $item->master_version }}, revision {{ $item->version }}): {{ str_replace('_', ' ', $currentIp->decision) }}</span></p>
        @else
            <p><span class="pill">Pending: no decision on master version {{ $item->master_version }}, revision {{ $item->version }}</span></p>
        @endif
        @foreach ($item->ipClearances->reverse() as $c)
            <p class="small">
                @if ($c->isVoid())
                    <span class="pill stale">VOID</span> <s>{{ str_replace('_', ' ', ucfirst($c->decision)) }}</s> decided by {{ $c->decided_by_name }}, {{ \App\Support\AuditTime::show($c->created_at) }}
                    · voided by {{ $c->voided_by_name }}, {{ \App\Support\AuditTime::show($c->voided_at) }}: {{ $c->void_reason }}. Not a decision.
                @else
                    <strong>{{ str_replace('_', ' ', ucfirst($c->decision)) }}</strong> decided by {{ $c->decided_by_name }}, {{ \App\Support\AuditTime::show($c->created_at) }}
                    · {{ $c->coversCurrentMaster($item) ? 'on the current master' : "on master version {$c->master_version}, revision {$c->item_version} (earlier master; does not cover the current text)" }}
                @endif
                <br><span class="muted">Entry {{ $c->id }} (entry numbers are shared by all items). Recorded by {{ $c->recordedByText() }}. Reference: {{ $c->reference }}@if ($c->note). {{ $c->note }}@endif</span>
                @foreach ($c->notes as $n)
                    <br><span class="muted">Correction note by {{ $n->written_by_name }}, {{ \App\Support\AuditTime::show($n->created_at) }}: {{ $n->note }} (The entry above is kept as recorded.)</span>
                    @if ($n->recorderNotes->isNotEmpty())
                        <br><span class="muted">Note {{ $n->id }} entered by {{ $n->recordedByFromNotes() }}. (The note is kept as written.)</span>
                    @endif
                @endforeach
                @if (! $c->isVoid() && $user->hasRole(\App\Enums\StaffRole::IP_CLEARANCE) && ! $user->isReadOnly())
                    <form method="POST" action="{{ route('staff.items.ip-clearance.void', [$item, $c->id]) }}" class="row">
                        @csrf
                        <input name="reason" required maxlength="500" placeholder="Why this entry is void (recorded in error)">
                        <button class="btn ghost">Void entry {{ $c->id }}</button>
                    </form>
                @endif
            </p>
        @endforeach
        @if (! config('examprep.ip_authorization_signed'))
            <p class="small"><strong>Not open yet.</strong> IP decisions are entered only after the IP Clearance Authorization is signed, which follows the final export. Until then no IP decision is recorded.</p>
        @elseif ($user->hasRole(\App\Enums\StaffRole::IP_CLEARANCE) && ! $user->isReadOnly() && $item->status !== \App\Enums\ItemStatus::Retired)
            @if (! $user->hasPersonalName())
                <p class="small"><strong>Your account name ("{{ $user->name }}") does not identify a person.</strong> IP decisions are recorded under the name of the person who takes them. Set your full name first.</p>
            @else
                <form method="POST" action="{{ route('staff.items.ip-clearance', $item) }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $item->version }}">
                    <label class="field"><span>Reference: the signed document the decision rests on. Give the file name, where it is kept, who signed it, when, and the item's line.</span><input name="reference" required maxlength="255"></label>
                    <label class="field"><span>Decided by: the full name of who took the decision, as on the signed document.</span><input name="decided_by" required maxlength="255" value="{{ old('decided_by', $user->name) }}"></label>
                    <label class="field"><span>Note: in a few words, which version was decided and, if not cleared, why.</span><textarea name="note"></textarea></label>
                    <p class="muted small">Recorded by you, {{ $user->name }}. When someone else decided, the entry shows "recorded by {{ $user->name }} (authorized by ...)".</p>
                    <div class="row">
                        <button class="btn ghost" name="decision" value="cleared">Record IP cleared (v{{ $item->version }})</button>
                        <button class="btn ghost" name="decision" value="not_cleared">Record not cleared</button>
                    </div>
                </form>
            @endif
        @endif
        @if ($item->status === \App\Enums\ItemStatus::Approved && ($blockers = $item->releaseBlockers()))
            <p class="small"><strong>Release blocked:</strong> {{ implode(' ', $blockers) }}</p>
        @endif
        <p class="muted small">"Pending" is the state of the current master: no valid IP decision on it yet. Entries below are the history; a VOID entry was recorded in error, stays visible and is not a decision. A correction note explains an entry and never changes it. The "cleared" button records Cleared on this master only; the "not cleared" button records a negative decision. Who decided and who entered it are kept apart: "decided by" is the person who took the decision, "recorded by" the account that entered it. A decision covers only the master it was taken on. Release needs IP cleared and fairness approved, both on the current master.</p>
    </section>

    <section class="card" style="margin-top:14px">
        <h2>Fairness review</h2>
        @php $currentFairness = $item->currentFairnessReview(); @endphp
        @if ($currentFairness)
            <p><span class="pill approved">Current master (master version {{ $item->master_version }}, revision {{ $item->version }}): {{ ucfirst($currentFairness->decision) }}</span></p>
        @elseif ($item->fairnessReviews->isNotEmpty())
            <p><span class="pill stale">Fairness review needed: no decision on master version {{ $item->master_version }}, revision {{ $item->version }}</span></p>
        @endif
        @forelse ($item->fairnessReviews as $f)
            <p class="small">
                <strong>Round {{ $f->round }}, English v{{ $f->english_version }}: {{ ucfirst($f->decision) }}</strong>
                @if ($f->coversCurrentMaster($item))
                    · on the current master
                @elseif ($co = $item->fairnessCarryOver($f))
                    · taken on master version {{ $co->from_master_version }}; kept for the current master (version {{ $co->to_master_version }}) with the text unchanged (text_sha256 {{ $co->text_sha256 }}): {{ $co->basis }}, {{ $co->decided_by }}, {{ $co->decided_on->toDateString() }}; signed form: {{ $co->referenceText() ?? 'not cited' }}. Recorded by {{ $co->recorded_by_name ?? $co->recordedByFromNotes() ?? 'no named person (recorded before names were kept)' }}, {{ $co->created_at?->toDateString() }}. Not a new decision.
                @elseif ($f->master_version !== null)
                    · on master version {{ $f->master_version }}, revision {{ $f->item_version }} (earlier master; does not cover the current text)
                @else
                    · on a text that never reached staging (history)
                @endif
                <br>
                ({{ $f->reviewer }}, {{ $f->reviewed_on->toDateString() }}@if ($f->fingerprint), fingerprint {{ $f->fingerprint }}@endif).
                @if ($f->checks === null)
                    Six checks and independence statement not transcribed: the packet was not attached.
                @else
                    @php $issues = collect($f->checks)->filter(fn ($v) => $v === 'issue')->keys(); @endphp
                    {{ $issues->isEmpty() ? 'All six checks OK.' : 'Issue: '.$issues->map(fn ($k) => \App\Models\FairnessReview::CHECKS[$k])->join('; ').'.' }}
                @endif
                @if ($f->note)<br><span class="muted">{{ $f->note }}</span>@endif
                <br><span class="muted">From {{ $f->packet }}.</span>
            </p>
        @empty
            <p class="muted">No fairness decision recorded.</p>
        @endforelse
        <p class="muted small">Recorded from signed packets. A decision covers only the master it was taken on; when the master changes, this item needs a new fairness decision. Recording a decision does not change the item's status.</p>
    </section>

    <div class="tr-grid" style="margin-top:14px">
        <section class="card">
            <h2>Status history</h2>
            <table class="grid">
                @foreach ($item->statusChanges as $c)
                    <tr>
                        <td>{{ \App\Support\AuditTime::show($c->created_at) }}</td>
                        <td>v{{ $c->item_version }}: {{ $c->from_status ?? 'new' }} → {{ $c->to_status }}</td>
                        <td>{{ $c->user?->name ?? 'import' }}@if ($c->note)<br><span class="muted">{{ $c->note }}</span>@endif</td>
                    </tr>
                @endforeach
            </table>
        </section>
        <section class="card">
            <h2>Source record</h2>
            <p class="small">
                Standard: {{ $item->source_ref ?? '—' }}<br>
                Authority: {{ $item->authority_source ?? '—' }}<br>
                Authority version: {{ $item->authority_version ?? '—' }}<br>
                Checked on: {{ $item->source_checked_on?->toDateString() ?? '—' }}
            </p>
            @if ($item->sourceRevisions->isNotEmpty())
                <table class="grid">
                    @foreach ($item->sourceRevisions as $r)
                        <tr>
                            <td>{{ \App\Support\AuditTime::show($r->created_at) }}</td>
                            <td>{{ $r->field }}<br><span class="muted small">on master v{{ $r->master_version }}, revision {{ $r->item_version }}</span></td>
                            <td><span class="muted">was:</span> {{ $r->old_value ?? '(blank)' }}<br><span class="muted">now:</span> {{ $r->new_value ?? '(blank)' }}<br><span class="muted small">Approved in {{ $r->approved_in }} ({{ $r->approved_on }})</span></td>
                        </tr>
                    @endforeach
                </table>
            @else
                <p class="muted small">No source record revision.</p>
            @endif
            <p class="muted small">A source record revision is not a text change: no new master, no new revision, content hash unchanged.</p>
        </section>
        <section class="card">
            <h2>Versions</h2>
            <table class="grid">
                @foreach ($item->versions as $v)
                    <tr><td>v{{ $v->version }}</td><td>{{ \App\Support\AuditTime::show($v->created_at) }}</td><td><code>{{ substr($v->content_hash, 0, 12) }}</code></td></tr>
                @endforeach
            </table>
        </section>
    </div>
@endsection

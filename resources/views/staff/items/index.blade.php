@extends('layouts.app')

@section('title', 'Item review')
@section('appClass', 'wide')

@section('content')
    <h1>Item review</h1>
    <p class="muted">
        Every item moves draft → BCBA content review → fairness review → approved → released.
        @if (config('examprep.release_gate_open'))
            <strong>Release is open</strong> (EXAMPREP_RELEASE_GATE_OPEN=true): an admin can release approved items to candidates. Close it again unless the Launch Gate has authorized release.
        @else
            Release is closed until the Launch Gate authorizes it (EXAMPREP_RELEASE_GATE_OPEN).
        @endif
        Changing a master’s text creates a new revision and sends it back to draft. A higher master version turns the language records made from the older one stale.
    </p>

    @if (auth()->user()->hasRole('admin') && ! auth()->user()->isReadOnly())
        <section class="card">
            <h2>Export for IP review</h2>
            <form method="GET" action="{{ route('staff.exports.ip-review') }}">
                <div class="row">
                    @foreach (\App\Services\IpReviewExport::DOMAINS as $d)
                        <label class="check"><input type="checkbox" name="domains[]" value="{{ $d }}" @checked(in_array($d, \App\Services\IpReviewExport::DEFAULT_DOMAINS, true))> <span>Domain {{ $d }}</span></label>
                    @endforeach
                </div>
                <button class="btn" type="submit">Download CSV</button>
            </form>
            <p class="muted small">
                Items in use only (retired items are left out): English text, sources, fairness and IP clearance on the current master,
                content_hash (the one IP and fairness decisions are tied to) and text_sha256 (recomputable from the text).
                Confidential: unreleased items. Each download is logged.
            </p>
            @if ($exports->isNotEmpty())
                <p class="muted small">Last exports:
                    {{ $exports->map(fn ($e) => \App\Support\AuditTime::show(\Illuminate\Support\Carbon::parse($e->created_at)).', '.$e->exported_by.' ('.$e->channel.'), '.$e->domains.', '.$e->item_count.' items, file sha256 '.substr($e->file_sha256, 0, 12).($e->hashes_match ? '' : ', HASH MISMATCH'))->join('; ') }}
                </p>
            @endif
        </section>
    @endif

    <div class="filters">
        <a href="{{ route('staff.items.index') }}" @if (! $status) aria-current="true" @endif>All ({{ $counts->sum() }})</a>
        @foreach (\App\Enums\ItemStatus::cases() as $s)
            <a href="{{ route('staff.items.index', ['status' => $s->value]) }}" @if ($status === $s->value) aria-current="true" @endif>{{ $s->label() }} ({{ $counts[$s->value] ?? 0 }})</a>
        @endforeach
    </div>

    <div class="scroll">
        <table class="grid">
            <thead><tr><th>Item</th><th>Domain</th><th>Task</th><th>Master version</th><th>Status</th><th>Language records</th></tr></thead>
            <tbody>
            @forelse ($items as $item)
                <tr>
                    <td><a href="{{ route('staff.items.show', $item) }}">{{ $item->code }}</a></td>
                    <td>{{ $item->domain->code }}. {{ $item->domain->name('en-US') }}</td>
                    <td>{{ $item->task?->code ?? 'not mapped' }}</td>
                    <td>v{{ $item->master_version }}</td>
                    <td><span class="pill {{ $item->status->value }}">{{ $item->status->label() }}</span></td>
                    <td>
                        @foreach ($item->currentTranslations()->reject(fn ($t) => $t->language_status === null) as $locale => $t)
                            <span class="pill {{ $t->language_status->value }}">{{ $locale }}: {{ str_replace('_', ' ', $t->language_status->value) }}</span>
                        @endforeach
                    </td>
                </tr>
            @empty
                <tr><td colspan="6">No items with this status. Run <code>php artisan items:import</code> to load the bank.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
@endsection

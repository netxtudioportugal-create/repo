@extends('layouts.app')

@section('title', __('app.qOf', ['i' => $index, 't' => $count]))

@php
    $labels = ['A', 'B', 'C', 'D'];
    $order = $si->displayOrder();
    $pick = $si->selected_option;
    $ok = $revealed && $pick === $key;
    $isLast = $index === $count;
    $locale = app()->getLocale();
    $contentLang = $fallback ? config('examprep.fallback_locale') : $locale;
    // Mirror Mode: the question and options are the English master's; the rationales are in $contentLang.
    $questionLang = $content->questionInEnglish ? config('examprep.fallback_locale') : $contentLang;
@endphp

@section('content')
    <div class="qtop">
        <span class="muted small">
            {{ $mode === 'review' ? __('app.reviewOf', ['i' => $index, 't' => $count]) : __('app.qOf', ['i' => $index, 't' => $count]) }}
        </span>
        @if ($mode === 'timed')
            @php
                $total = $session->started_at->diffInSeconds($session->ends_at, true);
                $left = max(0, (int) now()->diffInSeconds($session->ends_at, false));
                $warnAt = \App\Services\PracticeService::timedWarnings((int) round($total));
                $warnings = collect($warnAt)->mapWithKeys(fn ($m) => [$m * 60 => __('app.timeWarning', ['time' => \App\Support\Duration::words($m * 60, 'left')])]);
                $current = $warnings->filter(fn ($text, $at) => $left <= $at)->sortKeys()->first();
            @endphp
            <span class="timer" id="timer" data-ends-at="{{ $session->ends_at->toIso8601String() }}" data-warnings='@json($warnings)' aria-label="{{ __('app.timeLeft') }}">{{ sprintf('%d:%02d', intdiv($left, 60), $left % 60) }}</span>
        @elseif ($mode === 'domain')
            <a class="btn ghost" style="min-height:36px;padding:6px 14px" href="{{ route('home') }}">{{ __('app.exit') }}</a>
        @endif
    </div>
    @if ($mode === 'timed')
        {{-- Warnings at 15, 5 and 1 minutes left (only those inside the set). Shown on load without JavaScript; app.js updates it live. --}}
        <p class="pending" id="timeWarning" role="alert" @if (! $current) hidden @endif>{{ $current }}</p>
    @endif
    <div class="progress" aria-hidden="true"><span style="width:{{ $index / $count * 100 }}%"></span></div>

    @if ($staffView)
        <p class="pending" role="note">{{ __('app.testView') }}</p>
    @endif

    <p class="muted small" style="margin-bottom:6px">{{ $item->domain->code }}. {{ $item->domain->name() }}</p>

    @if ($fallback)
        <p class="pending">{{ __('app.pending') }}</p>
    @endif

    @if ($mode === 'preview')
        <div class="card small" role="note">
            <strong>Preview of {{ $item->code }} v{{ $item->version }} ({{ $item->status->label() }}).</strong>
            Nothing on this screen is saved.
            <span style="display:block;margin-top:6px">
                @foreach (config('examprep.locales') as $code => $meta)
                    <a href="{{ route('staff.items.preview', [$item, 'locale' => $code, 'reveal' => $revealed ? 1 : null]) }}" @if ($code === $previewLocale) aria-current="true" @endif>{{ $code }}</a>@if (! $loop->last) · @endif
                @endforeach
                · <a href="{{ route('staff.items.preview', [$item, 'locale' => $previewLocale, 'reveal' => $revealed ? null : 1]) }}">{{ $revealed ? 'Hide answer' : 'Show answer screen' }}</a>
                · <a href="{{ route('staff.items.show', $item) }}">Back to item</a>
            </span>
        </div>
    @endif

    <form method="POST" action="{{ in_array($mode, ['review', 'preview'], true) ? '#' : route('practice.answer', [$session, $si->position]) }}">
        @csrf
        <p class="stem" lang="{{ $questionLang }}">{{ $content->stem }}</p>

        <ul class="opts" lang="{{ $questionLang }}">
            @foreach ($order as $i => $canon)
                @php
                    $cls = '';
                    $tag = null;
                    if ($revealed) {
                        if ($canon === $key) { $cls = 'good'; $tag = __('app.keyed'); }
                        elseif ($canon === $pick) { $cls = 'bad'; $tag = __('app.yours'); }
                    }
                @endphp
                <li>
                    <label class="opt {{ $cls }} {{ $revealed ? 'locked' : '' }}">
                        <input type="radio" name="option" value="{{ $canon }}"
                               aria-label="{{ __('app.optLabel', ['l' => $labels[$i]]) }}: {{ $content->options[$canon] }}{{ $tag ? '. '.$tag : '' }}"
                               @checked($pick === $canon) @disabled($revealed)>
                        <span class="k" aria-hidden="true">{{ $labels[$i] }}</span>
                        <span>
                            {{ $content->options[$canon] }}
                            @if ($tag)<span class="tag">{{ $cls === 'good' ? '✓' : '✕' }} {{ $tag }}</span>@endif
                        </span>
                    </label>
                </li>
            @endforeach
        </ul>

        @if ($revealed)
            <div class="feedback" role="status">
                <strong>{{ in_array($mode, ['review', 'preview'], true) ? __('app.why') : ($ok ? __('app.correct') : __('app.incorrect')) }}</strong>
                @if ($mode === 'review' && ! $pick)
                    <p>{{ __('app.yourAnswerNone') }}</p>
                @endif
                <p lang="{{ $contentLang }}">
                    @if ($content->option_rationales)<strong>{{ __('app.whyKey') }}</strong>@endif{{ $content->rationale }}
                </p>
                @if (! $ok && $pick && ! empty($content->option_rationales[$pick]))
                    <p lang="{{ $contentLang }}"><strong>{{ __('app.whyYours') }}</strong>{{ $content->option_rationales[$pick] }}</p>
                @endif
                @if ($item->source_ref)
                    <p class="src">{{ __('app.source') }}: {{ $item->authority_source ?? 'RBT Ethics Code (2.0)' }}, {{ $item->source_ref }}</p>
                @endif
            </div>
        @endif

        @if ($mode === 'domain')
            @if (! $revealed)
                <button class="btn block" name="action" value="check">{{ __('app.check') }}</button>
            @else
                <button class="btn block" name="action" value="next">{{ $isLast ? __('app.finish') : __('app.next') }}</button>
            @endif
        @elseif ($mode === 'timed')
            <div class="row">
                @if ($index > 1)
                    <button class="btn ghost" name="action" value="prev">{{ __('app.prev') }}</button>
                @endif
                <button class="btn" name="action" value="{{ $isLast ? 'finish' : 'next' }}">{{ $isLast ? __('app.finish') : __('app.next') }}</button>
            </div>
        @endif
    </form>

    @if ($mode === 'timed')
        <form method="POST" action="{{ route('practice.finish', $session) }}" id="finishForm" style="margin-top:14px">
            @csrf
            <button class="btn ghost block" type="submit">{{ __('app.finishNow') }}</button>
        </form>
    @elseif ($mode === 'review')
        @if ($isLast)
            <a class="btn block" href="{{ route('practice.results', $session) }}">{{ __('app.back') }}</a>
        @else
            <a class="btn block" href="{{ route('practice.review', [$session, $index + 1]) }}">{{ __('app.next') }}</a>
        @endif
    @endif

    <p class="meta">
        @if ($staffView)
            @php $rs = $item->reviewState(); @endphp
            {{ $item->task
                ? __('app.itemMetaStaff', ['id' => $item->code, 'mv' => $item->masterVersionAt($si->item_version) ?? '?', 'rev' => $si->item_version, 'task' => $item->task->code, 'label' => $item->task->label()])
                : __('app.itemMetaStaffNoTask', ['id' => $item->code, 'mv' => $item->masterVersionAt($si->item_version) ?? '?', 'rev' => $si->item_version]) }}
            {{ __('app.reviewState', [
                'status' => __('app.state.'.$rs['status']),
                'bcba' => ($b = $rs['bcba_approval']) ? __('app.bcbaApprovedRef', ['ref' => $b['parsed']
                    ? $b['record'].', '.__($b['signed_on'] ? ($b['signed_both'] ? 'app.signedBothOn' : 'app.signedOn') : 'app.signed', ['date' => $b['signed_on']])
                    : $b['reference']]) : __('app.state.'.$rs['bcba']),
                'fairness' => __('app.state.'.$rs['fairness']),
                'ip' => __('app.state.'.$rs['ip']),
            ]) }}
        @else
            {{ __('app.itemMetaPublic', ['id' => $item->code, 'v' => $si->item_version]) }}
        @endif
    </p>
@endsection

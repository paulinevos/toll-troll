<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ isset($dataset) ? $bridgeTitles[$dataset] . ' · ' : '' }}Annotations · TollTroll</title>
    <link rel="icon" type="image/svg+xml" href="{{ $iconDataUri }}">
    @include('toll-troll-annotations::styles')
</head>
<body>
<a class="skip-link" href="#main">Skip to content</a>
<header>
    <div class="header-inner">
        <a class="brand" href="{{ route('toll-troll-annotations.index') }}" aria-label="TollTroll bridges"><img src="{{ $iconDataUri }}" alt="" width="44" height="44"><span>TollTroll</span></a>
        <span class="header-section">Annotations</span>
        @isset($dataset)<a class="back-link" href="{{ route('toll-troll-annotations.index') }}">All bridges <span aria-hidden="true">↗</span></a>@endisset
    </div>
</header>
<main id="main" tabindex="-1">
    @if(!isset($dataset))
        <div class="intro">
            <div><span class="eyebrow">Ground truth</span><h1>Bridges</h1><p class="muted">Each input entrypoint has its own bridge. Select one to review its cases.</p></div>
            <span class="tag">{{ $bridges->count() }} {{ \Illuminate\Support\Str::plural('bridge', $bridges->count()) }}</span>
        </div>
        @include('toll-troll-annotations::advice')
        <div class="bridge-list">
            @forelse($bridges as $name)
                <a class="panel bridge-card" href="{{ route('toll-troll-annotations.show', $name) }}">
                    <span class="eyebrow">Bridge</span><h2>{{ $bridgeTitles[$name] }}</h2>
                    @if($bridgeTitles[$name] !== $name)<p class="bridge-id muted small">{{ $name }}</p>@endif
                    <span class="bridge-action">Open review queue <span aria-hidden="true">→</span></span>
                </a>
            @empty
                <div class="panel empty"><span class="empty-mark" aria-hidden="true">＋</span><h2>No bridges available</h2><p class="muted">Capture annotations for a bridge and authorize this reviewer for its name.</p></div>
            @endforelse
        </div>
    @else
        <div class="intro">
            <div><span class="eyebrow">Bridge</span><h1>{{ $bridgeTitles[$dataset] }}</h1>
                @if($bridgeTitles[$dataset] !== $dataset)<p class="bridge-id muted small">{{ $dataset }}</p>@endif
            </div>
            <div class="counts"><span class="tag pending">{{ $pending }} pending</span><span class="muted small">{{ $cases->total() }} total cases</span></div>
        </div>
        @if(session('status'))<div class="notice" role="status">{{ session('status') }}</div>@endif
        @if($errors->any())<div class="notice error" role="alert" id="review-error">{{ $errors->first() }}</div>@endif
        @include('toll-troll-annotations::advice')
        <div class="layout">
            <aside>
                <details class="bridge-switcher">
                    <summary>Switch bridge</summary>
                    <nav aria-label="Bridges">
                        @foreach($bridges as $name)
                            <a href="{{ route('toll-troll-annotations.show', $name) }}" @if($name === $dataset) aria-current="true" @endif>{{ $bridgeTitles[$name] }}
                                @if($bridgeTitles[$name] !== $name)<span class="bridge-id muted small">{{ $name }}</span>@endif
                            </a>
                        @endforeach
                    </nav>
                </details>
                <h2 class="eyebrow queue-heading">Review queue</h2>
                <nav class="queue" aria-label="Annotation cases">
                    @foreach($cases as $case)
                        <a class="case" href="{{ route('toll-troll-annotations.show', [$dataset, $case->id, 'page' => $cases->currentPage()]) }}" @if($selected?->sample_key === $case->sample_key) aria-current="page" @endif>
                            <strong>{{ $case->sample_key }}</strong>
                            <span class="tag {{ $case->pending_decisions || $case->aggregate_pending ? 'pending' : 'pass' }}">{{ $case->pending_decisions || $case->aggregate_pending ? 'Pending' : 'Reviewed' }}</span>
                            <span class="case-meta muted small">{{ $case->decision_count }} {{ \Illuminate\Support\Str::plural('policy decision', $case->decision_count) }} · {{ $case->pending_decisions }} pending
                                @if($case->aggregate_pending) · Outcome review pending @endif
                            </span>
                        </a>
                    @endforeach
                </nav>
                <nav class="page-links" aria-label="Queue pages">
                    @if($cases->previousPageUrl())<a href="{{ $cases->previousPageUrl() }}">← Previous</a>@endif
                    @if($cases->nextPageUrl())<a href="{{ $cases->nextPageUrl() }}">Next →</a>@endif
                </nav>
            </aside>
            <section aria-label="Review case">
                @if($selected)
                    <nav class="case-navigation" aria-label="Previous case and next unreviewed case">
                        @if($previousUrl)<a href="{{ $previousUrl }}" rel="prev">← Previous case <kbd data-shortcuts hidden>Q / U</kbd></a>@else<span class="muted" aria-disabled="true">← Previous case</span>@endif
                        @if($nextUrl)<a href="{{ $nextUrl }}" rel="next">Next unreviewed case <kbd data-shortcuts hidden>E / O</kbd> →</a>@else<span class="muted" aria-disabled="true">Next unreviewed case →</span>@endif
                    </nav>
                    @php
                        $decisions = $evaluations->flatMap(fn ($evaluation) => $evaluation['decisions']);
                        $savedCount = $decisions->whereNotNull('label')->count();
                        $savedOutcomes = $evaluations->filter(fn ($evaluation) => isset($evaluation['annotation']->prediction['evaluation_id']));
                        $pendingOutcomes = $savedOutcomes->filter(fn ($evaluation) => !$evaluation['expected']['outcome_reviewed']
                            || !in_array($evaluation['expected']['needs_review'], ['yes', 'no', 'unknown'], true)
                            || count(array_filter($evaluation['expected']['branches'], fn ($label) => in_array($label, ['pass', 'fail', 'unknown'], true))) !== count($evaluation['branches']))->count();
                        $oldReviewVersion = old('review_version', $reviewVersion ?? 0);
                        $oldCaseSignature = old('case_signature', $caseSignature);
                    @endphp
                    <form class="review-panel" method="post" action="{{ route('toll-troll-annotations.store', [$dataset, $selected->id]) }}">
                        @csrf
                        <input type="hidden" name="review_version" value="{{ is_scalar($oldReviewVersion) ? $oldReviewVersion : $reviewVersion }}">
                        <input type="hidden" name="case_signature" value="{{ is_string($oldCaseSignature) ? $oldCaseSignature : $caseSignature }}">
                        <div class="panel case-state">
                            <div class="panel-heading"><span class="eyebrow">Case details · Saved state</span><span class="tag {{ $savedCount === $decisions->count() && !$pendingOutcomes ? 'pass' : 'pending' }}">{{ $savedCount === $decisions->count() && !$pendingOutcomes ? 'Case reviewed' : 'Review pending' }}</span></div>
                            <h2 class="case-title">{{ $selected->sample_key }}</h2>
                            <p class="policy"><strong>{{ $savedCount }} / {{ $decisions->count() }} policy labels saved</strong> · {{ $pendingOutcomes }} evaluation outcomes pending</p>
                            <p class="muted small">Review each input and run separately. Human labels are never preselected from predictions. Partial saves stay on this case; only a complete case advances.</p>
                        </div>
                        @foreach($evaluations as $evaluation)
                            @include('toll-troll-annotations::evaluation', ['evaluation' => $evaluation])
                        @endforeach
                        <div class="panel case-save">
                            <div class="form-footer"><button type="submit">Save case and advance <span aria-hidden="true">→</span></button><span class="muted small">Saves all selected labels together. Partial review is allowed. Does not dispatch work.</span></div>
                            <p class="small" id="review-draft" role="status" aria-live="polite"></p>
                            <div class="shortcut-help" data-shortcuts hidden>
                                <p class="muted">Focus or click a policy to activate its label shortcuts. Keys select, never save. <kbd>Ctrl / ⌘ + Enter</kbd> saves the case. Letter shortcuts pause while typing. Navigation warns before discarding unsaved changes.</p>
                            </div>
                        </div>
                    </form>
                @else
                    <div class="panel empty"><span class="empty-mark" aria-hidden="true">＋</span><h2>No cases yet</h2><p class="muted">Cases appear here when your application dispatches <code>AnnotationRequested</code>.</p></div>
                @endif
            </section>
        </div>
    @endif
</main>
<script>{!! $shortcutsScript !!}</script>
</body>
</html>

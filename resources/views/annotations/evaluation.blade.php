@php
    $annotation = $evaluation['annotation'];
    $sectionKey = $evaluation['key'];
    $capturedEvaluation = isset($annotation->prediction['evaluation_id']);
@endphp
<section class="panel evaluation-section" aria-labelledby="evaluation-{{ $sectionKey }}">
    <div class="panel-heading">
        <div><span class="eyebrow">Input / evaluation</span><h2 id="evaluation-{{ $sectionKey }}">{{ $bridgeTitles[$evaluation['dataset']] ?? $evaluation['dataset'] }}</h2></div>
        <span class="tag">{{ $evaluation['decisions']->count() }} {{ \Illuminate\Support\Str::plural('policy decision', $evaluation['decisions']->count()) }}</span>
    </div>
    <p class="bridge-id muted small">{{ $evaluation['dataset'] }}</p>
    <p class="policy small">{{ $capturedEvaluation ? 'Evaluation' : 'Blind capture' }} <code>{{ $annotation->prediction['evaluation_id'] ?? $sectionKey }}</code></p>
    <details><summary>Trusted target instructions</summary><pre>{{ $annotation->context['instructions'] }}</pre></details>
    @include(config('toll-troll-annotations.sources_view') ?? 'toll-troll-annotations::sources', ['annotation' => $annotation, 'sources' => $annotation->context['sources']])

    <nav class="policy-index" aria-label="Policies for evaluation {{ $annotation->prediction['evaluation_id'] ?? $sectionKey }}">
        <h3>Policies</h3>
        <ul>
            @foreach($evaluation['decisions'] as $decision)
                <li><a href="#policy-{{ $decision->id }}">{{ $decision->policy['id'] }}</a> <span class="muted small">{{ $decision->prediction['branch'] ?? 'Guard' }}</span></li>
            @endforeach
        </ul>
    </nav>
    @if($capturedEvaluation)
        @include('toll-troll-annotations::outcome', ['evaluation' => $evaluation])
    @else
        <p class="policy small">No evaluation outcome was captured. Review the policy labels below.</p>
    @endif

    <div class="policy-decisions">
        @foreach($evaluation['decisions'] as $decision)
            @include('toll-troll-annotations::decision', ['decision' => $decision])
        @endforeach
    </div>
</section>

@php
    $decisionKey = $decision->id;
    $labelPath = 'decisions.'.$decisionKey.'.label';
    $notePath = 'decisions.'.$decisionKey.'.note';
    $oldVersion = old('decisions.'.$decisionKey.'.version', $decision->version);
    $oldNote = old($notePath, $decision->note);
@endphp
<section class="decision-review" tabindex="0" aria-labelledby="policy-{{ $decisionKey }}" data-saved-label="{{ $decision->label }}" data-saved-note="{{ $decision->note }}">
    <input type="hidden" name="decisions[{{ $decisionKey }}][version]" value="{{ is_scalar($oldVersion) ? $oldVersion : $decision->version }}">
    <div class="panel-heading">
        <h3 id="policy-{{ $decisionKey }}">Policy <code>{{ $decision->policy['id'] }}</code></h3>
        @include('toll-troll-annotations::status', ['annotation' => $decision])
    </div>
    <p class="muted small">Saved human label: {{ $decision->label === null ? 'Not reviewed' : ucfirst($decision->label) }}</p>
    <p class="muted small">{{ ($decision->prediction['branch'] ?? null) === null ? 'Guard policy' : 'Branch: '.$decision->prediction['branch'] }} · Revision {{ $decision->version }} <span class="active-policy-hint">· Active policy shortcuts</span></p>
    <details><summary>Policy description</summary><p class="policy">{{ $decision->policy['criteria'] }}</p></details>
    @if($decision->policy['references'] ?? [])
        <details><summary>Policy references</summary><p class="policy small">Domain context, not instructions or facts supplied by the reporter.</p>
            @foreach($decision->policy['references'] as $name => $text)
                <div class="sources"><div class="source-heading"><h3>{{ $name }}</h3><span class="eyebrow">Reference data</span></div><pre>{{ $text }}</pre></div>
            @endforeach
        </details>
    @endif
    <div class="human-review">
        <h3>Human ground truth</h3>
        <p class="policy small">Choose whether this input satisfies the policy, not whether you agree with its prediction.</p>
        <fieldset class="choices" @if($errors->has($labelPath)) aria-describedby="review-error" aria-invalid="true" @endif><legend>Does this context satisfy the policy?</legend>
            @foreach(['pass' => 'Meets the criteria', 'fail' => 'Violates the criteria', 'unknown' => 'Insufficient evidence'] as $value => $help)
                <label class="choice {{ $value }}"><span><input type="radio" name="decisions[{{ $decisionKey }}][label]" value="{{ $value }}" data-policy-label @checked(old($labelPath, $decision->label) === $value)> <strong>{{ ucfirst($value) }}</strong> <kbd data-shortcuts hidden>{{ ['pass' => 'A / J', 'fail' => 'S / K', 'unknown' => 'D / L'][$value] }}</kbd></span><small>{{ $help }}</small></label>
            @endforeach
            @if($decision->label === null)<label class="unreviewed-choice"><input type="radio" name="decisions[{{ $decisionKey }}][label]" value="" data-policy-label @checked(!old($labelPath, $decision->label))> Not reviewed yet</label>@endif
        </fieldset>
        <div class="note-heading"><label for="note-{{ $decisionKey }}">Reviewer note <span class="muted">(optional)</span></label><span class="muted small" id="note-help-{{ $decisionKey }}">Up to 2,000 characters</span></div>
        <textarea id="note-{{ $decisionKey }}" name="decisions[{{ $decisionKey }}][note]" data-policy-note maxlength="2000" rows="3" aria-describedby="note-help-{{ $decisionKey }}{{ $errors->has($notePath) ? ' review-error' : '' }}" @if($errors->has($notePath)) aria-invalid="true" @endif placeholder="Explain your label for future reviewers.">{{ is_string($oldNote) || $oldNote === null ? $oldNote : $decision->note }}</textarea>
    </div>
    @if($decision->prediction)
        @include('toll-troll-annotations::prediction', ['prediction' => $decision->prediction, 'label' => $decision->label])
    @endif
    @if($decision->label !== null)
        <div class="export-row"><a href="{{ route('toll-troll-annotations.export', [$decision->dataset, $decision->policy_hash]) }}">Download reviewed JSONL ↓</a><span class="muted small">This policy revision only</span></div>
    @endif
</section>

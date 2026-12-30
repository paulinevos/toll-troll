@php
    $sectionKey = $evaluation['key'];
    $expected = $evaluation['expected'];
    $outcome = $evaluation['outcome'];
    $reviewPath = 'reviews.'.$sectionKey;
    $reviewName = 'reviews['.$sectionKey.']';
    $oldReviews = old('reviews', []);
    $hasOldReview = is_array($oldReviews) && is_array($oldReviews[$sectionKey] ?? null);
    $currentReview = $hasOldReview ? $oldReviews[$sectionKey] : $expected;
    $currentAllowed = collect($currentReview['allowed_branches'] ?? [])->filter(fn ($value) => is_string($value) || is_int($value))
        ->map(fn ($value) => (string) $value)->all();
@endphp
<section class="evaluation-outcome" aria-labelledby="outcome-{{ $sectionKey }}">
    <h3 id="outcome-{{ $sectionKey }}">Evaluation outcome</h3>
    <p class="policy small">TollTroll's allowed branches and review requirement, not an application action chosen by the consumer.</p>
    <div class="recorded-outcome">
        <h3>Recorded prediction</h3>
        @if($outcome === null)
            <p class="policy"><strong>Not captured</strong></p>
            <p class="muted small">Historical capture: only stored policy branch names are shown; the branch roster may be incomplete. No aggregate outcome is inferred from policy labels or verdicts.</p>
        @else
            <dl class="outcome-facts">
                <div><dt>Guarded</dt><dd>{{ $outcome['guarded'] ? 'Yes' : 'No' }}</dd></div>
                <div><dt>Review required</dt><dd>{{ $outcome['needs_review'] ? 'Yes' : 'No' }}</dd></div>
                <div><dt>Allowed branches</dt><dd>@forelse($outcome['allowed_branches'] as $branch)<span class="branch-name">{{ $branch }}</span>@empty None @endforelse</dd></div>
            </dl>
            <ul class="branch-predictions">
                @foreach($evaluation['branches'] as $branch)
                    <li><code>{{ $branch }}</code>: {{ array_key_exists($branch, $outcome['branches']) ? ($outcome['branches'][$branch] ? 'Pass' : 'Fail') : 'Not captured' }}</li>
                @endforeach
            </ul>
        @endif
    </div>
    <div class="human-review aggregate-review">
        <div class="panel-heading"><h3>Human ground truth · Evaluation</h3><span class="tag {{ $expected['outcome_reviewed'] ? 'pass' : 'pending' }}">Saved allowed set: {{ $expected['outcome_reviewed'] ? 'Confirmed' : 'Not confirmed' }}</span></div>
        <p class="policy small"><strong>Saved allowed branches:</strong>
            @if(!$expected['outcome_reviewed']) Not reviewed
            @elseif($expected['allowed_branches'] === []) None
            @else
                @foreach($expected['allowed_branches'] as $savedBranchIndex)<span class="branch-name">{{ $evaluation['branches'][$savedBranchIndex] }}</span>@endforeach
            @endif
        </p>
        <p class="policy small">Review branch labels separately from the allowed set. Selecting no allowed branches requires explicit confirmation.</p>
        @foreach($evaluation['branches'] as $branch)
            @php($branchIndex = $loop->index)
            <div class="branch-review">
                <div><label for="branch-{{ $sectionKey }}-{{ $branchIndex }}">Expected branch label: <code>{{ $branch }}</code></label><p class="muted small">Saved: {{ ucfirst($expected['branches'][$branchIndex] ?? 'Not reviewed') }}</p></div>
                <select id="branch-{{ $sectionKey }}-{{ $branchIndex }}" name="{{ $reviewName }}[branches][{{ $branchIndex }}]" data-review-control data-saved-value="{{ $expected['branches'][$branchIndex] ?? '' }}" @if($errors->has($reviewPath.'.branches.'.$branchIndex)) aria-invalid="true" aria-describedby="review-error" @endif>
                    @foreach(['' => 'Not reviewed', 'pass' => 'Pass', 'fail' => 'Fail', 'unknown' => 'Unknown'] as $value => $title)
                        <option value="{{ $value }}" @selected(($currentReview['branches'][$branchIndex] ?? '') === (string) $value)>{{ $title }}</option>
                    @endforeach
                </select>
            </div>
        @endforeach
        <fieldset class="allowed-branches" @if($errors->has($reviewPath.'.allowed_branches') || $errors->has($reviewPath.'.allowed_branches.*')) aria-invalid="true" aria-describedby="review-error" @endif><legend>Expected allowed branches</legend>
            @forelse($evaluation['branches'] as $branch)
                <label><input type="checkbox" name="{{ $reviewName }}[allowed_branches][]" value="{{ $loop->index }}" data-review-control data-saved-checked="{{ in_array($loop->index, $expected['allowed_branches'], true) ? '1' : '0' }}" @checked(in_array((string) $loop->index, $currentAllowed, true))> {{ $branch }}</label>
            @empty
                <p class="muted small">No branch names captured.</p>
            @endforelse
        </fieldset>
        <label class="outcome-confirm"><input type="checkbox" name="{{ $reviewName }}[outcome_reviewed]" value="1" data-review-control data-saved-checked="{{ $expected['outcome_reviewed'] ? '1' : '0' }}" @checked($currentReview['outcome_reviewed'] ?? false)> I have reviewed the expected allowed set, including if it is empty.</label>
        <div class="branch-review">
            <div><label for="needs-review-{{ $sectionKey }}">Should TollTroll require review?</label><p class="muted small">Saved: {{ ucfirst($expected['needs_review'] ?? 'Not reviewed') }}</p></div>
            <select id="needs-review-{{ $sectionKey }}" name="{{ $reviewName }}[needs_review]" data-review-control data-saved-value="{{ $expected['needs_review'] ?? '' }}" @if($errors->has($reviewPath.'.needs_review')) aria-invalid="true" aria-describedby="review-error" @endif>
                @foreach(['' => 'Not reviewed', 'yes' => 'Yes', 'no' => 'No', 'unknown' => 'Unknown'] as $value => $title)
                    <option value="{{ $value }}" @selected(($currentReview['needs_review'] ?? '') === (string) $value)>{{ $title }}</option>
                @endforeach
            </select>
        </div>
    </div>
</section>

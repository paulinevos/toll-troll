<?php

namespace Vos\TollTroll\Annotations;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AnnotationController
{
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer',
        'Content-Security-Policy' => "default-src 'none'; img-src data:; font-src data:; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'"];

    private function authorize(Request $request, ?string $dataset = null): void
    {
        abort_unless($request->user(), 403);
        if ($dataset !== null) {
            Gate::forUser($request->user())->authorize('review-toll-troll-annotations', [$dataset]);
        }
    }

    public function index(Request $request)
    {
        $this->authorize($request);

        return $this->view($request, []);
    }

    public function show(Request $request, string $dataset, ?string $id = null)
    {
        [$dataset, $datasets, $selected] = $this->group($request, $dataset, $id);
        $queue = new CaseQueue;
        $summaries = $queue->cases($dataset);
        $pending = $summaries->where('pending', true)->count();
        $page = LengthAwarePaginator::resolveCurrentPage();
        if ($selected !== null) {
            $position = $summaries->search(fn ($case) => $case['sample_key'] === $selected->sample_key);
            $page = intdiv($position, 15) + 1;
        }
        $slice = $summaries->forPage($page, 15);
        $models = CaseQueue::annotations($dataset)->whereIn('id', $slice->pluck('id'))->get()->keyBy('id');
        $items = $slice->map(fn ($summary) => $models[$summary['id']]->setAttribute('decision_count', $summary['decision_count'])
            ->setAttribute('pending_decisions', $summary['pending_decisions'])->setAttribute('aggregate_pending', $summary['aggregate_pending']))->values();
        $cases = new LengthAwarePaginator($items, $summaries->count(), 15, $page, ['path' => route('toll-troll-annotations.show', $dataset)]);
        $selected ??= $request->query('edge') === 'last' ? $cases->last() : $cases->first();
        $previousUrl = $nextUrl = null;
        $evaluations = collect();
        $reviewVersion = 0;
        $caseSignature = null;
        if ($selected !== null) {
            $summary = $summaries->first(fn ($case) => $case['sample_key'] === $selected->sample_key);
            $caseSignature = $summary['signature'];
            $position = $cases->getCollection()->search(fn ($case) => $case->sample_key === $selected->sample_key);
            $previousUrl = $position > 0
                ? route('toll-troll-annotations.show', [$dataset, $cases[$position - 1]->id])
                : ($cases->onFirstPage() ? null : route('toll-troll-annotations.show', [$dataset, 'page' => $cases->currentPage() - 1, 'edge' => 'last']));
            $next = $queue->next($summaries, $summary);
            $nextUrl = $next === null ? null : route('toll-troll-annotations.show', [$dataset, $next['id']]);
            $review = app(CaseReview::class)->where('case_group', $dataset)->where('sample_key', $selected->sample_key)->useWritePdo()->first();
            $reviewVersion = $review?->version ?? 0;
            $evaluations = (new CaseDecisions)->evaluations(CaseQueue::annotations($dataset)->where('sample_key', $selected->sample_key)->orderBy('id')->get(), $review?->expected ?? []);
        }

        return $this->view($request, compact('dataset', 'datasets', 'cases', 'selected', 'pending', 'previousUrl', 'nextUrl', 'evaluations', 'reviewVersion', 'caseSignature'));
    }

    private function group(Request $request, string $name, ?string $id = null): array
    {
        $this->authorize($request);
        $selected = $id === null ? null : app(Annotation::class)->newQuery()->useWritePdo()->findOrFail($id);
        if ($selected !== null && $name !== $selected->dataset && $name !== ($selected->case_group ?? $selected->dataset)) {
            $this->authorize($request, $name);
            abort(404);
        }
        $groups = $selected === null
            ? app(Annotation::class)->newQuery()->useWritePdo()->where('dataset', $name)->orWhere('case_group', $name)
                ->groupBy('dataset', 'case_group')->get(['dataset', 'case_group'])
                ->map(fn ($annotation) => $annotation->case_group ?? $annotation->dataset)->uniqueStrict()
            : collect([$selected->case_group ?? $selected->dataset]);
        if ($groups->count() > 1) {
            $this->authorize($request, $name);
            abort(409, 'This name identifies multiple case groups. Open a case-specific link or use an unambiguous group name.');
        }
        $name = $groups->first() ?? $name;
        $datasets = CaseQueue::annotations($name)->groupBy('dataset')->pluck('dataset')->all();
        foreach ($datasets ?: [$name] as $member) {
            $this->authorize($request, $member);
        }

        return [$name, $datasets, $selected];
    }

    private function view(Request $request, array $data)
    {
        $members = app(Annotation::class)->newQuery()->useWritePdo()->groupBy('dataset', 'case_group')->get(['dataset', 'case_group'])->toBase()
            ->groupBy(fn ($annotation) => $annotation->case_group ?? $annotation->dataset);
        $bridges = $members->filter(fn ($group) => $group->pluck('dataset')->uniqueStrict()->every(
            fn ($name) => Gate::forUser($request->user())->allows('review-toll-troll-annotations', [$name])))->keys()
            ->map(fn ($name) => (string) $name)->sort(SORT_STRING)->values();
        $memberDatasets = $members->only($bridges->all())->flatten()->pluck('dataset')->uniqueStrict();
        $titles = config('toll-troll-annotations.bridge_titles', []);
        $bridgeTitles = $bridges->merge($memberDatasets)->merge($data['datasets'] ?? [])->merge(isset($data['dataset']) ? [$data['dataset']] : [])->uniqueStrict()
            ->mapWithKeys(function (string $name) use ($titles) {
                $title = $titles[$name] ?? null;

                return [$name => is_string($title) && trim($title) !== '' ? trim($title) : $name];
            });
        $advice = (isset($data['dataset']) ? collect($data['datasets']) : $memberDatasets)
            ->flatMap(fn ($name) => app(AnalyzeAnnotations::class)->advice($name, (string) $request->user()->getAuthIdentifier()))->values();
        $shortcutsScript = file_get_contents(__DIR__.'/../../resources/js/annotations.js');
        $headers = self::HEADERS;
        // Only this package-owned script may execute; source context remains escaped.
        $headers['Content-Security-Policy'] .= "; script-src 'sha256-".base64_encode(hash('sha256', $shortcutsScript, true))."'";

        return response()->view('toll-troll-annotations::review', $data + compact('bridges', 'bridgeTitles', 'advice', 'shortcutsScript'), 200, $headers);
    }

    public function store(Request $request, string $dataset, string $id)
    {
        [$dataset, , $selected] = $this->group($request, $dataset, $id);
        $batch = $request->has('decisions');
        $input = $request->validate($batch ? [
            'decisions' => ['required', 'array'], 'decisions.*' => ['array:label,note,version'],
            'decisions.*.label' => ['nullable', 'in:pass,fail,unknown'], 'decisions.*.note' => ['nullable', 'string', 'max:2000'],
            'decisions.*.version' => ['required', 'integer', 'min:0'], 'review_version' => ['required', 'integer', 'min:0'],
            'case_signature' => ['required', 'string', 'size:64'],
            'reviews' => ['sometimes', 'array'], 'reviews.*' => ['array:branches,allowed_branches,needs_review,outcome_reviewed'],
            'reviews.*.branches' => ['sometimes', 'array'], 'reviews.*.branches.*' => ['nullable', 'in:pass,fail,unknown'],
            'reviews.*.allowed_branches' => ['sometimes', 'array'], 'reviews.*.allowed_branches.*' => ['integer', 'min:0'],
            'reviews.*.needs_review' => ['nullable', 'in:yes,no,unknown'], 'reviews.*.outcome_reviewed' => ['sometimes', 'boolean'],
        ] : ['label' => ['required', 'in:pass,fail,unknown'], 'note' => ['nullable', 'string', 'max:2000'], 'version' => ['required', 'integer', 'min:0']]);

        [$next, $status] = DB::transaction(function () use ($request, $dataset, $selected, $id, $input, $batch) {
            $members = CaseQueue::annotations($dataset)->where('sample_key', $selected->sample_key)->orderBy('id')->get()->keyBy('id');
            $signature = hash('sha256', $members->keys()->sort()->values()->toJson());
            abort_if($batch && $input['case_signature'] !== $signature, 409, 'This case has new or removed decisions. Reload before reviewing it.');
            $decisions = $batch ? $input['decisions'] : [$id => $input];
            abort_unless(array_diff(array_keys($decisions), $members->keys()->all()) === [], 422, 'A decision does not belong to this case.');
            foreach ($decisions as $decisionId => $decision) {
                if (($decision['label'] ?? null) === null) {
                    continue;
                }
                $case = $members[$decisionId];
                $case->fill(['label' => $decision['label'], 'note' => $decision['note'] ?? null, 'reviewer_id' => (string) $request->user()->getAuthIdentifier(),
                    'version' => (int) $decision['version'] + 1, 'reviewed_at' => now()]);
                // getDirty() supplies encrypted database values; each revision check prevents lost reviews.
                $changed = app(Annotation::class)->whereKey($decisionId)->where('version', (int) $decision['version'])->update($case->getDirty());
                abort_unless($changed === 1, 409, 'Another reviewer saved this case. Reload before labeling it.');
                DB::table('toll_troll_annotation_reviews')->insert([
                    'annotation_id' => $decisionId, 'version' => $case->version, 'label' => $case->label,
                    'note' => $case->getAttributes()['note'], 'reviewer_id' => $case->reviewer_id, 'created_at' => now(),
                ]);
            }
            if ($batch) {
                $this->saveCaseReview($request, $dataset, $selected->sample_key, $members, $signature, $input);
            }
            $queue = new CaseQueue;
            $summaries = $queue->cases($dataset);
            $summary = $summaries->first(fn ($case) => $case['sample_key'] === $selected->sample_key);
            if ($summary['pending']) {
                return [$id, 'Ground truth saved. This case still has unreviewed decisions.'];
            }
            $next = $queue->next($summaries, $summary);
            // Resolve the destination inside the transaction so lookup failures cannot leave a half-saved case.
            if ($next !== null) {
                CaseQueue::annotations($dataset)->findOrFail($next['id']);
            }

            return [$next['id'] ?? $id, $next === null ? 'Ground truth saved. No unreviewed cases remain.' : 'Ground truth saved.'];
        });

        return redirect()->route('toll-troll-annotations.show', [$dataset, $next])->with('status', $status)->withHeaders(self::HEADERS);
    }

    private function saveCaseReview(Request $request, string $group, string $key, Collection $members, string $signature, array $input): void
    {
        $decisions = new CaseDecisions;
        $review = app(CaseReview::class)->firstOrCreate(['case_group' => $group, 'sample_key' => $key], [
            'expected' => [], 'version' => 0, 'complete' => false, 'annotation_signature' => $signature,
            'reviewer_id' => (string) $request->user()->getAuthIdentifier(),
        ]);
        $expected = $decisions->expected($decisions->evaluations($members, $review->expected), $input['reviews'] ?? []);
        $review->fill(['expected' => $expected, 'version' => (int) $input['review_version'] + 1,
            'complete' => $decisions->complete($expected), 'annotation_signature' => $signature,
            'reviewer_id' => (string) $request->user()->getAuthIdentifier()]);
        $changed = app(CaseReview::class)->whereKey($review->id)->where('version', (int) $input['review_version'])->update($review->getDirty());
        abort_unless($changed === 1, 409, 'Another reviewer saved this case. Reload before labeling it.');
        DB::table('toll_troll_case_review_history')->insert([
            'case_review_id' => $review->id, 'version' => $review->version, 'expected' => $review->getAttributes()['expected'],
            'reviewer_id' => $review->reviewer_id, 'created_at' => now(),
        ]);
    }

    public function dismissAdvice(Request $request, string $dataset, string $analysisId, string $suggestionKey)
    {
        $this->authorize($request, $dataset);
        abort_unless(config('toll-troll-annotations.analysis.enabled'), 404);
        $analysis = app(AnnotationAnalysis::class)->where('dataset', $dataset)->findOrFail($analysisId);
        abort_unless(collect($analysis->suggestions)->contains(fn ($suggestion) => AnnotationAnalysis::suggestionKey($suggestion) === $suggestionKey), 404);

        DB::table('toll_troll_annotation_advice_dismissals')->upsert([
            'analysis_id' => $analysis->id, 'reviewer_id' => (string) $request->user()->getAuthIdentifier(), 'suggestion_key' => $suggestionKey,
        ], ['analysis_id', 'reviewer_id', 'suggestion_key'], ['suggestion_key']);

        return ($request->boolean('dashboard')
            ? redirect()->route('toll-troll-annotations.index')
            : redirect()->route('toll-troll-annotations.show', $dataset))->withHeaders(self::HEADERS);
    }

    public function export(Request $request, string $dataset, string $hash)
    {
        $this->authorize($request, $dataset);
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $hash), 404);
        $query = app(Annotation::class)->where('dataset', $dataset)->where('policy_hash', $hash)->whereNotNull('label');
        abort_unless((clone $query)->exists(), 404);

        return response()->streamDownload(function () use ($query) {
            foreach ($query->orderBy('id')->cursor() as $case) {
                echo json_encode(['id' => $case->id, 'bridge' => $case->dataset, 'expected' => $case->label, 'instructions' => $case->context['instructions'],
                    'sources' => $case->context['sources'], 'policy' => $case->policy, 'note' => $case->note,
                    ...($case->prediction === null ? [] : ['prediction' => $case->prediction]),
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
            }
        }, $dataset.'-'.$hash.'.jsonl', self::HEADERS + ['Content-Type' => 'application/x-ndjson']);
    }
}

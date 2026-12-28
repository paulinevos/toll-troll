<?php

namespace Vos\TollTroll\Annotations;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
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
        $this->authorize($request, $dataset);
        // The preceding POST may have selected a case that has not reached a read replica.
        $query = app(Annotation::class)->where('dataset', $dataset)->useWritePdo();
        $selected = $id === null ? null : (clone $query)->findOrFail($id);
        $pending = (clone $query)->whereNull('label')->count();
        $page = LengthAwarePaginator::resolveCurrentPage();
        if ($selected) {
            // Locate the case in the pending-first queue, including after a save moves it.
            $segment = (clone $query)->when($selected->label === null,
                fn ($query) => $query->whereNull('label'), fn ($query) => $query->whereNotNull('label'));
            $before = (clone $segment)->where('created_at', $selected->created_at)->where('id', '<', $selected->id)->count();
            if ($selected->created_at !== null) {
                $before += (clone $segment)->whereNull('created_at')->count()
                    + (clone $segment)->where('created_at', '<', $selected->created_at)->count();
            }
            $before += $selected->label === null ? 0 : $pending;
            $page = intdiv($before, 15) + 1;
        }
        // Undated cases sort first by ID in each review group, regardless of database null ordering.
        $offset = ($page - 1) * 15;
        $ordered = (clone $query)->orderBy('created_at')->orderBy('id');
        $items = collect();
        foreach ([
            (clone $ordered)->whereNull('label')->whereNull('created_at'),
            (clone $ordered)->whereNull('label')->whereNotNull('created_at'),
            (clone $ordered)->whereNotNull('label')->whereNull('created_at'),
            (clone $ordered)->whereNotNull('label')->whereNotNull('created_at'),
        ] as $segment) {
            $count = (clone $segment)->count();
            if ($offset >= $count) {
                $offset -= $count;

                continue;
            }
            $items = $items->concat($segment->offset($offset)->limit(15 - $items->count())->get());
            $offset = 0;
            if ($items->count() === 15) {
                break;
            }
        }
        $cases = new LengthAwarePaginator($items, (clone $query)->count(), 15, $page, ['path' => route('toll-troll-annotations.show', $dataset)]);
        $selected ??= $request->query('edge') === 'last' ? $cases->last() : $cases->first();
        $previousUrl = $nextUrl = null;
        if ($selected) {
            $position = $cases->getCollection()->search(fn ($case) => $case->id === $selected->id);
            $previousUrl = $position > 0
                ? route('toll-troll-annotations.show', [$dataset, $cases[$position - 1]->id])
                : ($cases->onFirstPage() ? null : route('toll-troll-annotations.show', [$dataset, 'page' => $cases->currentPage() - 1, 'edge' => 'last']));
            $next = $this->nextPending($selected);
            $nextUrl = $next === null ? null : route('toll-troll-annotations.show', [$dataset, $next->id]);
        }

        return $this->view($request, compact('dataset', 'cases', 'selected', 'pending', 'previousUrl', 'nextUrl'));
    }

    private function nextPending(Annotation $case): ?Annotation
    {
        $query = app(Annotation::class)->where('dataset', $case->dataset)->whereNull('label')->where('id', '!=', $case->id)
            ->useWritePdo()->orderBy('created_at')->orderBy('id');

        $next = (clone $query)->when($case->created_at === null,
            fn ($query) => $query->whereNull('created_at')->where('id', '>', $case->id),
            fn ($query) => $query->where('created_at', '>=', $case->created_at)->where(function ($query) use ($case) {
                $query->where('created_at', '>', $case->created_at)
                    ->orWhere(fn ($query) => $query->where('created_at', $case->created_at)->where('id', '>', $case->id));
            }))->first();
        if ($next !== null) {
            return $next;
        }

        // Move from undated to dated cases before wrapping; never revisit the selected case itself.
        $undated = (clone $query)->whereNull('created_at');
        $dated = (clone $query)->whereNotNull('created_at');

        return $case->created_at === null ? $dated->first() ?? $undated->first() : $undated->first() ?? $dated->first();
    }

    private function view(Request $request, array $data)
    {
        $bridges = app(Annotation::class)->newQuery()->useWritePdo()->groupBy('dataset')->orderBy('dataset')->pluck('dataset')
            ->filter(fn ($name) => Gate::forUser($request->user())->allows('review-toll-troll-annotations', [$name]));
        $titles = config('toll-troll-annotations.bridge_titles', []);
        $bridgeTitles = $bridges->merge(isset($data['dataset']) ? [$data['dataset']] : [])
            ->mapWithKeys(function (string $name) use ($titles) {
                $title = $titles[$name] ?? null;

                return [$name => is_string($title) && trim($title) !== '' ? trim($title) : $name];
            });
        $advice = (isset($data['dataset']) ? collect([$data['dataset']]) : $bridges)
            ->flatMap(fn ($name) => app(AnalyzeAnnotations::class)->advice($name, (string) $request->user()->getAuthIdentifier()))->values();
        $shortcutsScript = file_get_contents(__DIR__.'/../../resources/js/annotations.js');
        $headers = self::HEADERS;
        // Only this package-owned script may execute; source context remains escaped.
        $headers['Content-Security-Policy'] .= "; script-src 'sha256-".base64_encode(hash('sha256', $shortcutsScript, true))."'";

        return response()->view('toll-troll-annotations::review', $data + compact('bridges', 'bridgeTitles', 'advice', 'shortcutsScript'), 200, $headers);
    }

    public function store(Request $request, string $dataset, string $id)
    {
        $this->authorize($request, $dataset);
        $input = $request->validate(['label' => ['required', 'in:pass,fail,unknown'], 'note' => ['nullable', 'string', 'max:2000'], 'version' => ['required', 'integer', 'min:0']]);

        $next = DB::transaction(function () use ($request, $dataset, $id, $input) {
            $case = app(Annotation::class)->where('dataset', $dataset)->findOrFail($id);
            $case->fill(['label' => $input['label'], 'note' => $input['note'] ?? null, 'reviewer_id' => (string) $request->user()->getAuthIdentifier(),
                'version' => (int) $input['version'] + 1, 'reviewed_at' => now()]);
            // getDirty() supplies encrypted database values; the conditional update prevents lost reviews.
            $changed = app(Annotation::class)->whereKey($id)->where('version', (int) $input['version'])->update($case->getDirty());
            abort_unless($changed === 1, 409, 'Another reviewer saved this case. Reload before labeling it.');
            DB::table('toll_troll_annotation_reviews')->insert([
                'annotation_id' => $id, 'version' => $case->version, 'label' => $case->label,
                'note' => $case->getAttributes()['note'], 'reviewer_id' => $case->reviewer_id, 'created_at' => now(),
            ]);

            return $this->nextPending($case);
        });

        return redirect()->route('toll-troll-annotations.show', [$dataset, $next?->id ?? $id])
            ->with('status', $next === null ? 'Ground truth saved. No unreviewed cases remain.' : 'Ground truth saved.')->withHeaders(self::HEADERS);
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

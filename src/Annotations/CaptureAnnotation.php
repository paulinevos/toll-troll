<?php

namespace Vos\TollTroll\Annotations;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CaptureAnnotation
{
    public function handle(AnnotationRequested $event): void
    {
        $this->store($event);
    }

    public function handleEvaluation(EvaluationReviewRequested $event): void
    {
        DB::transaction(function () use ($event) {
            $evaluation = $event->evaluation;
            $branches = array_map($evaluation->allows(...), array_keys($evaluation->branches));
            $outcome = ['guarded' => $evaluation->guarded(), 'needs_review' => $evaluation->needsReview(),
                'branches' => array_combine(array_keys($evaluation->branches), $branches),
                'allowed_branches' => array_values(array_filter(array_keys($evaluation->branches), $evaluation->allows(...)))];
            foreach ([null, ...array_keys($evaluation->branches)] as $branch) {
                foreach ($branch === null ? $evaluation->guards : $evaluation->branches[$branch] as $result) {
                    $this->store(new AnnotationRequested($event->dataset, $event->key, $evaluation->context, $result->policy, $event->caseGroup), [
                        'evaluation_id' => $evaluation->id,
                        'branch' => $branch,
                        'verdict' => $result->verdict->value,
                        'assessments' => $result->assessments,
                        'variants' => $evaluation->variants,
                        'errors' => $evaluation->errors,
                    ], $outcome);
                }
            }
        });
    }

    private function store(AnnotationRequested $event, ?array $prediction = null, ?array $outcome = null): void
    {
        $policy = Annotation::policySnapshot($event->policy);
        $policyHash = hash('sha256', json_encode($policy, JSON_THROW_ON_ERROR));
        $identity = [$event->dataset, $event->key, $event->context->fingerprint(), $policyHash];
        if ($prediction !== null) {
            $identity[] = $prediction;
        }
        $fingerprint = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
        // Outcome metadata must not change identities or replace pre-existing human reviews.
        if ($prediction !== null && $outcome !== null) {
            $prediction['outcome'] = $outcome;
        }

        $case = app(Annotation::class)->firstOrCreate(['fingerprint' => $fingerprint], [
            'dataset' => $event->dataset, 'sample_key' => $event->key, 'case_group' => $event->caseGroup,
            'context' => (array) $event->context, 'policy' => $policy, 'policy_hash' => $policyHash,
            'prediction' => $prediction,
        ]);
        if (($case->case_group ?? $case->dataset) !== ($event->caseGroup ?? $event->dataset)) {
            throw new InvalidArgumentException('Adapt existing capture identity metadata before assigning it to another case group.');
        }

        if ($case->wasRecentlyCreated && config('toll-troll-annotations.analysis.enabled')) {
            app(AnalyzeAnnotations::class)->recordRevision($event->dataset, $policy['id'], $policyHash);
        }
    }
}

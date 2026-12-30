<?php

declare(strict_types=1);

namespace Vos\TollTroll\Annotations;

use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class CaseDecisions
{
    public function evaluations(Collection $annotations, array $expected = []): Collection
    {
        return $annotations->groupBy(fn ($annotation) => hash('sha256', json_encode([
            $annotation->dataset, $annotation->prediction['evaluation_id'] ?? null, $annotation->context,
        ], JSON_THROW_ON_ERROR)))->map(function ($decisions, $key) use ($expected) {
            $annotation = $decisions->first();
            $outcome = $decisions->pluck('prediction')->pluck('outcome')->filter()->first();
            $branches = collect(array_keys($outcome['branches'] ?? []))
                ->merge($decisions->map(fn ($decision) => $decision->prediction['branch'] ?? null)->filter(fn ($name) => $name !== null))
                ->map(fn ($name) => (string) $name)->uniqueStrict()->sort(SORT_STRING)->values()->all();
            $saved = $expected[$key] ?? [];
            $savedAllowed = array_map('strval', $saved['allowed_branches'] ?? []);

            return ['key' => $key, 'dataset' => $annotation->dataset, 'annotation' => $annotation,
                'decisions' => $decisions, 'branches' => $branches, 'outcome' => $outcome,
                'expected' => ['branches' => array_map(fn ($name) => $saved['branches'][$name] ?? null, $branches),
                    'allowed_branches' => array_keys(array_filter($branches, fn ($name) => in_array($name, $savedAllowed, true))),
                    'needs_review' => $saved['needs_review'] ?? null, 'outcome_reviewed' => $saved['outcome_reviewed'] ?? false]];
        })->values();
    }

    public function expected(Collection $evaluations, array $input): array
    {
        $known = $evaluations->filter(fn ($evaluation) => isset($evaluation['annotation']->prediction['evaluation_id']))->keyBy('key');
        if (array_diff(array_keys($input), $known->keys()->all()) !== []) {
            throw ValidationException::withMessages(['reviews' => 'An evaluation does not belong to this case. Reload before reviewing it.']);
        }

        return $known->map(function ($evaluation, $key) use ($input) {
            $review = $input[$key] ?? $evaluation['expected'];
            $branches = $evaluation['branches'];
            $indexes = array_keys($branches);
            if (array_diff(array_keys($review['branches'] ?? []), $indexes) !== []
                || array_diff($review['allowed_branches'] ?? [], $indexes) !== []) {
                throw ValidationException::withMessages(['reviews' => 'A branch does not belong to this evaluation. Reload before reviewing it.']);
            }

            return ['branches' => array_combine($branches, array_map(fn ($index) => $review['branches'][$index] ?? null, $indexes)),
                'allowed_branches' => array_values(array_unique(array_map(fn ($index) => $branches[(int) $index], $review['allowed_branches'] ?? []))),
                'needs_review' => $review['needs_review'] ?? null, 'outcome_reviewed' => (bool) ($review['outcome_reviewed'] ?? false)];
        })->all();
    }

    public function complete(array $expected): bool
    {
        return collect($expected)->every(fn ($review) => $review['outcome_reviewed'] && $review['needs_review'] !== null
            && collect($review['branches'])->every(fn ($label) => $label !== null));
    }
}

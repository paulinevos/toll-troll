<?php

declare(strict_types=1);

namespace Vos\TollTroll\Annotations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class CaseQueue
{
    public static function annotations(string $group): Builder
    {
        return app(Annotation::class)->newQuery()->useWritePdo()->where(function ($query) use ($group) {
            $query->where('case_group', $group)->orWhere(fn ($query) => $query->whereNull('case_group')->where('dataset', $group));
        });
    }

    public function cases(string $group): Collection
    {
        // Queue construction reads only identity/status metadata, never decrypting other cases' inputs.
        $annotations = self::annotations($group)->get(['id', 'sample_key', 'created_at', 'label']);
        $predicted = self::annotations($group)->whereNotNull('prediction')->pluck('id')->flip();
        $reviews = app(CaseReview::class)->where('case_group', $group)->useWritePdo()
            ->get(['sample_key', 'complete', 'annotation_signature'])->keyBy('sample_key');

        return $annotations->groupBy('sample_key')->map(function ($members, $key) use ($predicted, $reviews) {
            $ids = $members->pluck('id')->sort()->values();
            $signature = hash('sha256', $ids->toJson());
            $review = $reviews->get($key);
            $aggregatePending = $members->contains(fn ($member) => $predicted->has($member->id))
                && (! $review?->complete || $review->annotation_signature !== $signature);
            $pending = $members->whereNull('label')->count();

            return ['id' => $ids->first(), 'sample_key' => (string) $key, 'decision_count' => $members->count(),
                'pending_decisions' => $pending, 'aggregate_pending' => $aggregatePending,
                'pending' => $pending > 0 || $aggregatePending, 'signature' => $signature,
                'created_at' => $members->contains(fn ($member) => $member->created_at === null) ? null : $members->min('created_at')];
        })->sort(function ($left, $right) {
            return [$left['pending'] ? 0 : 1, $left['created_at'] === null ? 0 : 1, $left['created_at'], $left['id']]
                <=> [$right['pending'] ? 0 : 1, $right['created_at'] === null ? 0 : 1, $right['created_at'], $right['id']];
        })->values();
    }

    public function next(Collection $cases, array $selected): ?array
    {
        $pending = $cases->where('pending', true)->reject(fn ($case) => $case['sample_key'] === $selected['sample_key'])->sortBy([
            fn ($left, $right) => [$left['created_at'] === null ? 0 : 1, $left['created_at'], $left['id']]
                <=> [$right['created_at'] === null ? 0 : 1, $right['created_at'], $right['id']],
        ]);
        $next = $pending->first(fn ($case) => [$case['created_at'] === null ? 0 : 1, $case['created_at'], $case['id']]
            > [$selected['created_at'] === null ? 0 : 1, $selected['created_at'], $selected['id']]);

        return $next ?? $pending->first();
    }
}

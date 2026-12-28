<?php

declare(strict_types=1);

namespace Vos\TollTroll\Tests\Concerns;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Vos\TollTroll\Annotations\Annotation;
use Vos\TollTroll\Annotations\AnnotationRequested;
use Vos\TollTroll\Context;
use Vos\TollTroll\Policy;

trait ReviewsPendingAnnotations
{
    public function test_saves_and_next_navigation_follow_only_pending_cases_across_pages_and_wrap_within_the_dataset(): void
    {
        $this->freezeTime();
        $this->actingAs(new GenericUser(['id' => 7]));
        Gate::define('review-toll-troll-annotations', fn ($user, $dataset) => $dataset === 'support');
        $ids = [];
        foreach ([...range(1, 18), 99] as $i) {
            $ids[$i] = sprintf('00000000-0000-4000-8000-%012d', $i);
            $seconds = match ($i) {
                1 => 1, 2 => 0, 18 => -1, default => intdiv($i, 2)
            };
            app(Annotation::class)->create([
                'id' => $ids[$i], 'dataset' => $i === 99 ? 'private' : 'support', 'sample_key' => 'case-'.$i,
                'context' => (array) new Context('Triage.', ['report' => 'Example report.']),
                'policy' => Annotation::policySnapshot(Policy::bugReport()), 'policy_hash' => str_repeat('a', 64),
                'fingerprint' => hash('sha256', 'case-'.$i), 'created_at' => now()->startOfDay()->addSeconds($seconds),
                'label' => in_array($i, [4, 18], true) ? 'pass' : null,
            ]);
        }
        $base = '/toll-troll/annotations/support';
        $visit = function (string $url, string $expectedKey) {
            $page = $this->get($url)->assertOk()->assertDontSee('case-99');
            $document = new \DOMDocument;
            $previous = libxml_use_internal_errors(true);
            $document->loadHTML($page->getContent());
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $xpath = new \DOMXPath($document);
            $this->assertSame($expectedKey, $xpath->evaluate('string(//h2[@class="case-title"])'));
            $this->assertSame($expectedKey, $xpath->evaluate('string(//a[@aria-current="page"]/strong)'));

            return [
                'prev' => $xpath->evaluate('string(//nav[@class="case-navigation"]/a[@rel="prev"]/@href)'),
                'next' => $xpath->evaluate('string(//nav[@class="case-navigation"]/a[@rel="next"]/@href)'),
                'page' => $page['cases']->currentPage(),
            ];
        };
        $first = $visit($base, 'case-2');
        $this->assertSame('', $first['prev']);
        $tied = $visit($first['next'], 'case-1');
        $visit($tied['next'], 'case-3');
        $boundary = $visit($base.'/'.$ids[16], 'case-16');
        $secondPage = $visit($boundary['next'], 'case-17');
        $this->assertSame(2, $secondPage['page']);
        $visit($secondPage['prev'], 'case-16');

        $url = $base.'/'.$ids[16];
        $this->from($url)->post($url, ['label' => 'invalid', 'version' => '0'])->assertRedirect($url)->assertSessionHasErrors('label');
        $this->post($url, ['label' => 'pass', 'version' => '1'])->assertStatus(409)->assertHeaderMissing('Location');
        $this->assertNull(app(Annotation::class)->findOrFail($ids[16])->label);
        $this->assertSame(0, DB::table('toll_troll_annotation_reviews')->count());
        $this->post($url, ['label' => 'fail', 'note' => 'Saved review.', 'version' => '0'])->assertRedirect($base.'/'.$ids[17]);
        $this->post($url, ['label' => 'pass', 'note' => 'Stale review.', 'version' => '0'])->assertStatus(409)->assertHeaderMissing('Location');
        $saved = app(Annotation::class)->findOrFail($ids[16]);
        $this->assertSame('fail', $saved->label);
        $this->assertSame('Saved review.', $saved->note);
        $this->assertSame(1, $saved->version);
        $this->assertSame(1, DB::table('toll_troll_annotation_reviews')->count());

        $reviewed = $visit($url.'?page=1', 'case-16');
        $visit($reviewed['next'], 'case-17');
        $middle = $visit($base.'/'.$ids[4], 'case-4');
        $visit($middle['next'], 'case-5');
        $oldest = $visit($base.'/'.$ids[18], 'case-18');
        $visit($oldest['next'], 'case-2');
        $skipped = $visit($base.'/'.$ids[3], 'case-3');
        $visit($skipped['next'], 'case-5');
        $lastPending = $visit($base.'/'.$ids[17], 'case-17');
        $visit($lastPending['next'], 'case-2');
        $this->post($base.'/'.$ids[17], ['label' => 'unknown', 'version' => '0'])->assertRedirect($base.'/'.$ids[2]);

        app(Annotation::class)->where('dataset', 'support')->whereNull('label')->where('id', '!=', $ids[3])->update(['label' => 'pass']);
        $onlyPending = $visit($base.'/'.$ids[3], 'case-3');
        $this->assertSame('', $onlyPending['next']);
        $tail = $visit($base.'/'.$ids[17], 'case-17');
        $visit($tail['next'], 'case-3');
        $lastUrl = $base.'/'.$ids[3];
        $this->post($lastUrl, ['label' => 'pass', 'version' => '0'])->assertRedirect($lastUrl)
            ->assertSessionHas('status', 'Ground truth saved. No unreviewed cases remain.');
        $complete = $visit($lastUrl, 'case-3');
        $this->assertSame('', $complete['next']);
        $visit($complete['prev'], 'case-1');
        $this->assertSame(0, app(Annotation::class)->where('dataset', 'support')->whereNull('label')->count());
        $this->assertNull(app(Annotation::class)->findOrFail($ids[99])->label);
        $this->assertSame(3, DB::table('toll_troll_annotation_reviews')->count());
        $this->get('/toll-troll/annotations/private/'.$ids[99])->assertForbidden();
    }

    public function test_next_case_lookup_failure_rolls_back_the_review_and_allows_retrying_the_same_revision(): void
    {
        $this->actingAs(new GenericUser(['id' => 7]));
        Gate::define('review-toll-troll-annotations', fn () => true);
        Event::dispatch(new AnnotationRequested('support', 'current', new Context('Triage.', ['report' => 'First report.']), Policy::bugReport()));
        Event::dispatch(new AnnotationRequested('support', 'next', new Context('Triage.', ['report' => 'Second report.']), Policy::bugReport()));
        $current = app(Annotation::class)->where('sample_key', 'current')->sole();
        $next = app(Annotation::class)->where('sample_key', 'next')->sole();
        $unavailable = true;
        Event::listen('eloquent.retrieved: '.get_class($next), function (Annotation $case) use ($next, &$unavailable) {
            if ($unavailable && $case->id === $next->id) {
                throw new \RuntimeException('Next case is unavailable.');
            }
        });

        $url = '/toll-troll/annotations/support/'.$current->id;
        $input = ['label' => 'fail', 'note' => 'Retryable review.', 'version' => '0'];
        $this->post($url, $input)->assertStatus(500);
        $saved = $current->fresh();
        $this->assertNull($saved->label);
        $this->assertNull($saved->note);
        $this->assertSame(0, $saved->version);
        $this->assertSame(0, DB::table('toll_troll_annotation_reviews')->count());

        $unavailable = false;
        $this->post($url, $input)->assertRedirect('/toll-troll/annotations/support/'.$next->id);
        $this->assertSame('fail', $current->fresh()->label);
        $this->assertSame('Retryable review.', $current->fresh()->note);
        $this->assertSame(1, $current->fresh()->version);
        $this->assertSame(1, DB::table('toll_troll_annotation_reviews')->count());
    }

    public function test_undated_cases_sort_first_in_each_review_group_and_save_without_changing_timestamps(): void
    {
        $this->actingAs(new GenericUser(['id' => 7]));
        Gate::define('review-toll-troll-annotations', fn () => true);
        $ids = [];
        foreach (range(1, 36) as $i) {
            $ids[$i] = sprintf('00000000-0000-4000-8000-%012d', $i);
            app(Annotation::class)->create([
                'id' => $ids[$i], 'dataset' => 'support', 'sample_key' => 'case-'.$i,
                'context' => (array) new Context('Triage.', ['report' => 'Report '.$i]),
                'policy' => Annotation::policySnapshot(Policy::bugReport()), 'policy_hash' => str_repeat('a', 64),
                'fingerprint' => hash('sha256', 'undated-'.$i), 'created_at' => $i % 2 === 0 ? null : '1900-01-01 00:00:00',
                'label' => $i > 18 ? 'pass' : null,
            ]);
        }
        $this->assertNull(app(Annotation::class)->findOrFail($ids[2])->created_at);
        $base = '/toll-troll/annotations/support';
        $this->get($base)->assertOk()->assertViewHas('selected', fn ($case) => $case->id === $ids[2]);
        $order = [2, 4, 6, 8, 10, 12, 14, 16, 18, 1, 3, 5, 7, 9, 11, 13, 15, 17,
            20, 22, 24, 26, 28, 30, 32, 34, 36, 19, 21, 23, 25, 27, 29, 31, 33, 35];
        foreach (array_chunk($order, 15) as $page => $numbers) {
            $response = $this->get($base.'?page='.($page + 1))->assertOk();
            $this->assertSame(array_map(fn ($i) => 'case-'.$i, $numbers), $response['cases']->pluck('sample_key')->all());
        }
        foreach ([2 => 1, 18 => 1, 1 => 1, 15 => 2, 20 => 2, 36 => 2, 19 => 2, 21 => 2, 25 => 3, 35 => 3] as $number => $page) {
            $response = $this->get($base.'/'.$ids[$number])->assertOk()->assertSee('aria-current="page"', false);
            $this->assertSame($page, $response['cases']->currentPage());
            $this->assertTrue($response['cases']->contains('id', $ids[$number]));
        }
        $this->assertSame(url($base.'/'.$ids[13]), $this->get($base.'/'.$ids[15])->assertOk()['previousUrl']);
        $this->assertSame(url($base.'/'.$ids[1]), $this->get($base.'/'.$ids[18])->assertOk()['nextUrl']);
        $this->assertSame(url($base.'/'.$ids[2]), $this->get($base.'/'.$ids[17])->assertOk()['nextUrl']);
        $this->assertSame(url($base.'/'.$ids[1]), $this->get($base.'/'.$ids[20])->assertOk()['nextUrl']);

        $this->post($base.'/'.$ids[2], ['label' => 'fail', 'version' => '0'])->assertRedirect($base.'/'.$ids[4]);
        $saved = app(Annotation::class)->findOrFail($ids[2]);
        $this->assertSame('fail', $saved->label);
        $this->assertNull($saved->created_at);
        $this->assertSame(1, $saved->version);
        $this->post($base.'/'.$ids[2], ['label' => 'pass', 'version' => '0'])->assertStatus(409);
        $this->assertSame('fail', $saved->fresh()->label);
        $this->assertSame(1, DB::table('toll_troll_annotation_reviews')->count());

        app(Annotation::class)->whereNull('label')->whereNotNull('created_at')->update(['label' => 'pass']);
        $this->assertSame(url($base.'/'.$ids[4]), $this->get($base.'/'.$ids[18])->assertOk()['nextUrl']);
        $this->assertSame(url($base.'/'.$ids[4]), $this->get($base.'/'.$ids[17])->assertOk()['nextUrl']);
        app(Annotation::class)->whereNull('label')->where('id', '!=', $ids[4])->update(['label' => 'pass']);
        $this->assertNull($this->get($base.'/'.$ids[4])->assertOk()['nextUrl']);
        $this->post($base.'/'.$ids[4], ['label' => 'unknown', 'version' => '0'])->assertRedirect($base.'/'.$ids[4])
            ->assertSessionHas('status', 'Ground truth saved. No unreviewed cases remain.');
        $this->get($base.'/'.$ids[4])->assertOk()->assertViewHas('nextUrl', null);
        $this->assertNull(app(Annotation::class)->findOrFail($ids[4])->created_at);
    }
}

<?php

declare(strict_types=1);

namespace Vos\TollTroll\Tests\Concerns;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Vos\TollTroll\Agents\AnnotationAdvisor;
use Vos\TollTroll\Annotations\AnalyzeAnnotations;
use Vos\TollTroll\Annotations\Annotation;
use Vos\TollTroll\Annotations\AnnotationRequested;
use Vos\TollTroll\Annotations\CaseReview;
use Vos\TollTroll\Annotations\EvaluationReviewRequested;
use Vos\TollTroll\Context;
use Vos\TollTroll\Evaluation;
use Vos\TollTroll\Policy;
use Vos\TollTroll\PolicyResult;
use Vos\TollTroll\Verdict;

trait ReviewsPendingAnnotations
{
    public function test_index_authorizes_distinct_numeric_looking_datasets_in_a_group(): void
    {
        $this->actingAs(new GenericUser(['id' => 7]));
        foreach (['1', '01'] as $dataset) {
            Event::dispatch(new AnnotationRequested($dataset, 'case-1', new Context('Triage.', ['state' => $dataset]), Policy::bugReport(), caseGroup: 'private-group'));
        }
        Gate::define('review-toll-troll-annotations', fn ($user, $dataset) => $dataset === '1');
        $this->get('/toll-troll/annotations')->assertOk()->assertDontSee('private-group');
        $this->get('/toll-troll/annotations/private-group')->assertForbidden();
    }

    public function test_grouped_advice_and_numeric_group_titles_render_on_the_index(): void
    {
        $this->actingAs(new GenericUser(['id' => 7]));
        Gate::define('review-toll-troll-annotations', fn () => true);
        config()->set('toll-troll-annotations.analysis', array_replace(config('toll-troll-annotations.analysis'), [
            'enabled' => true, 'min_reviewed' => 3, 'min_disagreements' => 3,
        ]));
        config()->set('toll-troll-annotations.bridge_titles', ['match' => 'Match advice title', '1' => 'Group one', '01' => 'Group zero one']);
        foreach (range(1, 3) as $number) {
            Event::dispatch(new EvaluationReviewRequested('match', 'case-'.$number, new Evaluation('run-'.$number,
                new Context('Triage.', ['state' => 'State '.$number]), [], [], ['accept' => [new PolicyResult(Policy::bugReport(), Verdict::Fail)]]), caseGroup: 'run-a'));
        }
        app(Annotation::class)->where('dataset', 'match')->update(['label' => 'pass', 'version' => 1, 'reviewed_at' => now()]);
        AnnotationAdvisor::fake(fn ($prompt) => ['suggestions' => [['category' => 'policy_wording', 'finding' => 'Grouped advice is visible.',
            'change' => 'Clarify the policy.', 'validation' => 'Benchmark held-out cases.',
            'annotation_ids' => array_column(json_decode($prompt, true)['cases'], 'id'),
        ]]])->preventStrayPrompts();
        app(AnalyzeAnnotations::class)->analyze('match');
        foreach (['1', '01'] as $group) {
            Event::dispatch(new AnnotationRequested('stage-'.$group, 'case-1', new Context('Triage.', ['state' => $group]), Policy::bugReport(), caseGroup: $group));
        }
        $this->get('/toll-troll/annotations')->assertOk()->assertSee('Grouped advice is visible.')->assertSee('Match advice title')
            ->assertSee('Group one')->assertSee('Group zero one');
    }

    public function test_invalid_aggregate_input_redirects_back_to_validation_feedback(): void
    {
        $this->actingAs(new GenericUser(['id' => 7]));
        Gate::define('review-toll-troll-annotations', fn () => true);
        Event::dispatch(new EvaluationReviewRequested('support', 'case-1', new Evaluation('run', new Context('Triage.', ['state' => 'State']),
            [], [], ['accept' => [new PolicyResult(Policy::bugReport(), Verdict::Fail)]])));
        $annotation = app(Annotation::class)->sole();
        $url = '/toll-troll/annotations/support/'.$annotation->id;
        $page = $this->get($url)->assertOk();
        $key = $page['evaluations'][0]['key'];
        $input = ['case_signature' => $page['caseSignature'], 'review_version' => '0',
            'decisions' => [$annotation->id => ['label' => 'pass', 'version' => '0']]];
        foreach ([['reviews' => 'invalid'], ['reviews' => [$key => 'invalid']], ['reviews' => [$key => ['allowed_branches' => 'invalid']]],
            ['reviews' => [$key => ['allowed_branches' => [[]]]]], ['case_signature' => []], ['review_version' => []],
            ['decisions' => [$annotation->id => ['label' => 'pass', 'version' => []]]],
            ['decisions' => [$annotation->id => ['label' => 'pass', 'version' => '0', 'note' => []]]],
        ] as $invalid) {
            $this->from($url)->post($url, array_replace($input, $invalid))->assertRedirect($url)->assertSessionHasErrors();
            $this->get($url)->assertOk()->assertSee('id="review-error"', false);
        }
        $this->assertNull($annotation->fresh()->label);
        $this->assertSame(0, app(CaseReview::class)->count());
    }

    public function test_numeric_looking_branch_names_have_distinct_controls_and_saved_expectations(): void
    {
        $this->actingAs(new GenericUser(['id' => 7]));
        Gate::define('review-toll-troll-annotations', fn () => true);
        Event::dispatch(new EvaluationReviewRequested('support', 'case-1', new Evaluation('run', new Context('Triage.', ['state' => 'State']), [], [], [
            '01' => [new PolicyResult(Policy::bugReport(), Verdict::Pass)],
            '1.0' => [new PolicyResult(Policy::featureRequest(), Verdict::Fail)],
            '1' => [],
        ])));
        $members = app(Annotation::class)->orderBy('id')->get();
        $url = '/toll-troll/annotations/support/'.$members[0]->id;
        $page = $this->get($url)->assertOk();
        $this->assertSame(['01', '1', '1.0'], $page['evaluations'][0]['branches']);
        $key = $page['evaluations'][0]['key'];
        $input = ['case_signature' => $page['caseSignature'], 'review_version' => '0',
            'decisions' => $members->mapWithKeys(fn ($member) => [$member->id => ['label' => 'pass', 'version' => '0']])->all(),
            'reviews' => [$key => ['branches' => ['pass', 'fail', 'unknown'], 'allowed_branches' => ['0', '1', '2'], 'needs_review' => 'no', 'outcome_reviewed' => '1']]];
        $this->post($url, $input)->assertRedirect($url);
        $review = app(CaseReview::class)->sole();
        $this->assertSame(['01' => 'pass', 1 => 'fail', '1.0' => 'unknown'], $review->expected[$key]['branches']);
        $this->assertSame(['01', '1', '1.0'], $review->expected[$key]['allowed_branches']);
        $this->assertTrue($review->complete);
        $expected = $review->expected;
        $expected[$key]['allowed_branches'] = ['01', 1, '1.0'];
        $review->update(['expected' => $expected]);
        $this->assertSame([0, 1, 2], $this->get($url)->assertOk()['evaluations'][0]['expected']['allowed_branches']);
    }

    public function test_partial_aggregate_saves_preserve_omitted_evaluations_and_leave_new_sections_pending(): void
    {
        $this->actingAs(new GenericUser(['id' => 7]));
        Gate::define('review-toll-troll-annotations', fn () => true);
        foreach (['first', 'second'] as $run) {
            Event::dispatch(new EvaluationReviewRequested('support', 'case-1', new Evaluation($run, new Context('Triage.', ['state' => $run]),
                [], [], ['accept' => [new PolicyResult(Policy::bugReport(), Verdict::Fail)]])));
        }
        $members = app(Annotation::class)->orderBy('id')->get();
        $url = '/toll-troll/annotations/support/'.$members[0]->id;
        $page = $this->get($url)->assertOk();
        [$first, $second] = $page['evaluations']->pluck('key')->all();
        $input = ['case_signature' => $page['caseSignature'], 'review_version' => '0',
            'decisions' => $members->mapWithKeys(fn ($member) => [$member->id => ['label' => 'pass', 'version' => '0']])->all(),
            'reviews' => [$first => ['branches' => ['pass'], 'allowed_branches' => ['0'], 'needs_review' => 'yes', 'outcome_reviewed' => '1']]];
        $this->post($url, $input)->assertRedirect($url);
        $saved = app(CaseReview::class)->sole()->expected[$first];
        $input['review_version'] = '1';
        $input['decisions'] = [$members[0]->id => ['label' => 'fail', 'version' => '1']];
        $input['reviews'] = [$second => ['branches' => ['unknown'], 'needs_review' => 'no', 'outcome_reviewed' => '1']];
        $this->post($url, $input)->assertRedirect($url);
        $review = app(CaseReview::class)->sole();
        $this->assertSame($saved, $review->expected[$first]);
        $this->assertTrue($review->complete);
        $expected = $review->expected;
        $input['review_version'] = '2';
        $input['decisions'][$members[0]->id]['version'] = '2';
        unset($input['reviews']);
        $this->post($url, $input)->assertRedirect($url);
        $this->assertSame($expected, $review->fresh()->expected);

        Event::dispatch(new EvaluationReviewRequested('support', 'case-1', new Evaluation('later', new Context('Triage.', ['state' => 'New input']),
            [], [], ['accept' => [new PolicyResult(Policy::bugReport(), Verdict::Pass)]])));
        $input['case_signature'] = $this->get($url)->assertOk()['caseSignature'];
        $input['review_version'] = '3';
        $input['decisions'][$members[0]->id]['version'] = '3';
        $this->post($url, $input)->assertRedirect($url);
        $review = $review->fresh();
        $this->assertSame($expected[$first], $review->expected[$first]);
        $this->assertSame($expected[$second], $review->expected[$second]);
        $this->assertFalse($review->complete);
        $this->assertCount(3, $review->expected);
    }

    public function test_dataset_only_queue_links_resolve_groups_without_guessing_ambiguous_memberships(): void
    {
        $this->actingAs(new GenericUser(['id' => 7]));
        Gate::define('review-toll-troll-annotations', fn () => true);
        foreach (['match', 'proposal'] as $dataset) {
            Event::dispatch(new AnnotationRequested($dataset, 'case-1', new Context('Triage.', ['state' => $dataset.' input']), Policy::bugReport(), caseGroup: 'run-a'));
        }
        $base = '/toll-troll/annotations/';
        $page = $this->get($base.'match')->assertOk()->assertSee('match input')->assertSee('proposal input');
        $this->assertSame('run-a', $page['dataset']);
        $this->assertSame(1, $page['cases']->total());
        $this->assertCount(2, $page['evaluations']);
        Gate::define('review-toll-troll-annotations', fn ($user, $dataset) => $dataset === 'match');
        $this->get($base.'match')->assertForbidden();
        Gate::define('review-toll-troll-annotations', fn () => true);

        Event::dispatch(new AnnotationRequested('match', 'case-2', new Context('Triage.', ['state' => 'Other run']), Policy::bugReport(), caseGroup: 'run-b'));
        $this->get($base.'match')->assertStatus(409)->assertDontSee('match input')->assertDontSee('Other run');
        $this->get($base.'run-a')->assertOk()->assertSee('proposal input')->assertDontSee('Other run');
        $other = app(Annotation::class)->where('case_group', 'run-b')->sole();
        $this->get($base.'match/'.$other->id)->assertOk()->assertSee('Other run')->assertDontSee('proposal input');

        // A name can be both a canonical group and a dataset in a different group.
        Event::dispatch(new AnnotationRequested('run-a', 'case-3', new Context('Triage.', ['state' => 'Colliding dataset']), Policy::bugReport(), caseGroup: 'run-c'));
        $this->get($base.'run-a')->assertStatus(409)->assertDontSee('proposal input')->assertDontSee('Colliding dataset');
        $this->get($base.'run-c')->assertOk()->assertSee('Colliding dataset')->assertDontSee('proposal input');
        $first = app(Annotation::class)->where('dataset', 'proposal')->sole();
        $this->get($base.'run-a/'.$first->id)->assertOk()->assertSee('proposal input')->assertDontSee('Colliding dataset');

        Event::dispatch(new AnnotationRequested('proposal', 'legacy-case', new Context('Triage.', ['state' => 'Ungrouped input']), Policy::bugReport()));
        $this->get($base.'proposal')->assertStatus(409)->assertDontSee('Ungrouped input')->assertDontSee('proposal input');
    }

    public function test_case_pages_group_explicit_stages_keep_inputs_and_reviews_and_isolate_other_groups(): void
    {
        $this->actingAs(new GenericUser(['id' => 7]));
        Gate::define('review-toll-troll-annotations', fn () => true);
        foreach ([['match', 'run-a', 'case-1', 'Original state'], ['proposal', 'run-a', 'case-1', 'Changed proposal state'],
            ['match', 'run-b', 'case-1', 'OTHER_RUN'], ['match', 'run-a', 'case-2', 'OTHER_CASE']] as [$stage, $group, $key, $text]) {
            Event::dispatch(new EvaluationReviewRequested($stage, $key, new Evaluation($group.'-'.$stage.'-'.$key,
                new Context('Triage.', ['state' => $text]), [], [], ['accept' => [
                    new PolicyResult(Policy::bugReport(), Verdict::Pass), new PolicyResult(Policy::featureRequest(), Verdict::Fail),
                ], 'empty' => []]), caseGroup: $group));
        }
        $first = app(Annotation::class)->where('case_group', 'run-a')->where('sample_key', 'case-1')->orderBy('id')->firstOrFail();
        $this->post('/toll-troll/annotations/match/'.$first->id, ['label' => 'fail', 'note' => 'Existing review.', 'version' => '0'])->assertRedirect();
        $before = $first->fresh()->getRawOriginal();
        $page = $this->get('/toll-troll/annotations/match/'.$first->id)->assertOk()
            ->assertSee('Original state')->assertSee('Changed proposal state')->assertDontSee('OTHER_RUN')->assertDontSee('OTHER_CASE');
        $this->assertSame('run-a', $page['dataset']);
        $this->assertSame(2, $page['cases']->total());
        $this->assertCount(2, $page['evaluations']);
        $this->assertSame(['accept', 'empty'], $page['evaluations'][0]['branches']);
        $this->assertSame([], $page['evaluations'][0]['outcome']['allowed_branches']);
        $this->assertFalse($page['evaluations'][0]['outcome']['needs_review']);
        $this->assertEquals($before, $first->fresh()->getRawOriginal());
        $this->assertSame(1, DB::table('toll_troll_annotation_reviews')->count());
        $this->assertSame(0, app(CaseReview::class)->count());
        $this->get('/toll-troll/annotations/run-b/'.$first->id)->assertNotFound();

        Gate::define('review-toll-troll-annotations', fn ($user, $dataset) => $dataset === 'match');
        $this->get('/toll-troll/annotations/run-a')->assertForbidden();
        $this->get('/toll-troll/annotations/match/'.$first->id)->assertForbidden();
        $this->post('/toll-troll/annotations/match/'.$first->id, ['label' => 'pass', 'version' => '1'])->assertForbidden();
        $this->get('/toll-troll/annotations')->assertOk()->assertDontSee('run-a');
        $this->assertEquals($before, $first->fresh()->getRawOriginal());
    }

    public function test_partial_case_saves_persist_decisions_atomically_and_advance_only_after_all_outcomes_are_reviewed(): void
    {
        $this->actingAs(new GenericUser(['id' => 7]));
        Gate::define('review-toll-troll-annotations', fn () => true);
        foreach (['first', 'second'] as $key) {
            Event::dispatch(new EvaluationReviewRequested('support', $key, new Evaluation('run-'.$key,
                new Context('Triage.', ['state' => 'State '.$key]), [], [], ['accept' => [
                    new PolicyResult(Policy::bugReport(), Verdict::Fail), new PolicyResult(Policy::featureRequest(), Verdict::Pass),
                ]])));
        }
        $first = app(Annotation::class)->where('sample_key', 'first')->orderBy('id')->get();
        $second = app(Annotation::class)->where('sample_key', 'second')->orderBy('id')->firstOrFail();
        $url = '/toll-troll/annotations/support/'.$first[0]->id;
        $page = $this->get($url)->assertOk();
        $evaluation = $page['evaluations'][0];
        $key = $evaluation['key'];
        $partial = ['case_signature' => $page['caseSignature'], 'review_version' => '0',
            'decisions' => [$first[0]->id => ['label' => 'pass', 'note' => 'Human correction.', 'version' => '0']]];
        $this->post($url, $partial)->assertRedirect($url)->assertSessionHas('status', 'Ground truth saved. This case still has unreviewed decisions.');
        $this->assertSame('pass', $first[0]->fresh()->label);
        $this->assertNull($first[1]->fresh()->label);
        $this->assertFalse(app(CaseReview::class)->sole()->complete);
        $this->assertSame(1, app(CaseReview::class)->sole()->version);
        $this->assertSame(2, $this->get($url)->assertOk()['pending']);

        $complete = ['case_signature' => $page['caseSignature'], 'review_version' => '1',
            'decisions' => [$first[1]->id => ['label' => 'unknown', 'version' => '0']],
            'reviews' => [$key => ['branches' => ['pass'], 'allowed_branches' => ['0'], 'needs_review' => 'yes', 'outcome_reviewed' => '1']]];
        // A stale aggregate revision must roll back the otherwise valid new policy label.
        $stale = $complete;
        $stale['review_version'] = '0';
        $this->post($url, $stale)->assertStatus(409);
        $this->assertNull($first[1]->fresh()->label);
        $this->assertSame(1, DB::table('toll_troll_annotation_reviews')->count());
        $this->assertSame(1, DB::table('toll_troll_case_review_history')->count());
        $invalid = $complete;
        $invalid['reviews'][$key]['allowed_branches'] = ['9'];
        $this->postJson($url, $invalid)->assertUnprocessable();
        $foreign = $complete;
        $foreign['decisions'][$second->id] = ['label' => 'fail', 'version' => '0'];
        $this->postJson($url, $foreign)->assertUnprocessable();
        $this->assertNull($first[1]->fresh()->label);
        $this->assertNull($second->fresh()->label);
        $this->post($url, $complete)->assertRedirect('/toll-troll/annotations/support/'.$second->id);
        $review = app(CaseReview::class)->sole();
        $this->assertTrue($review->complete);
        $this->assertSame(2, $review->version);
        $this->assertSame(['branches' => ['accept' => 'pass'], 'allowed_branches' => ['accept'], 'needs_review' => 'yes', 'outcome_reviewed' => true], $review->expected[$key]);
        $this->assertSame('fail', $first[0]->fresh()->prediction['verdict']);
        $this->assertSame('pass', $first[0]->fresh()->label);
        $this->assertSame('unknown', $first[1]->fresh()->label);
        $this->assertSame(1, $this->get($url)->assertOk()['pending']);
        $this->post($url, $complete)->assertStatus(409);
        $this->assertSame(2, DB::table('toll_troll_annotation_reviews')->count());
        $this->assertSame(2, DB::table('toll_troll_case_review_history')->count());
        $this->assertStringNotContainsString('allowed_branches', DB::table('toll_troll_case_reviews')->value('expected'));
        $this->assertStringNotContainsString('allowed_branches', DB::table('toll_troll_case_review_history')->value('expected'));

        // An explicitly reviewed empty allowed set is different from an unanswered form.
        $empty = $complete;
        $empty['review_version'] = '2';
        $empty['decisions'][$first[1]->id]['version'] = '1';
        unset($empty['reviews'][$key]['allowed_branches']);
        $this->post($url, $empty)->assertRedirect('/toll-troll/annotations/support/'.$second->id);
        $this->assertTrue($review->fresh()->complete);
        $this->assertSame([], $review->fresh()->expected[$key]['allowed_branches']);

        // A later capture reopens the case; an old form cannot certify the new set of decisions.
        Event::dispatch(new EvaluationReviewRequested('support', 'first', new Evaluation('later-run',
            new Context('Triage.', ['state' => 'New state']), [], [], ['new' => [new PolicyResult(Policy::bugReport(), Verdict::Pass)]])));
        $this->assertSame(2, $this->get($url)->assertOk()['pending']);
        $this->post($url, $complete)->assertStatus(409);
        app(CaseReview::class)->where('case_group', 'support')->delete();
        $this->assertSame(0, DB::table('toll_troll_case_review_history')->count());
        $this->assertSame(3, DB::table('toll_troll_annotation_reviews')->count());
    }

    public function test_legacy_stage_adaptation_preserves_raw_captures_and_unavailable_outcomes_are_not_inferred(): void
    {
        $this->actingAs(new GenericUser(['id' => 7]));
        Gate::define('review-toll-troll-annotations', fn () => true);
        foreach (['match', 'proposal', 'unrelated'] as $dataset) {
            Event::dispatch(new AnnotationRequested($dataset, 'shared-key', new Context('Triage.', ['state' => $dataset.' input']), Policy::bugReport()));
            app(Annotation::class)->where('dataset', $dataset)->sole()->update(['prediction' => [
                'evaluation_id' => 'legacy-'.$dataset, 'branch' => 'accept', 'verdict' => 'pass', 'assessments' => [], 'variants' => [], 'errors' => [],
            ]]);
        }
        $first = app(Annotation::class)->where('dataset', 'match')->sole();
        $this->post('/toll-troll/annotations/match/'.$first->id, ['label' => 'fail', 'note' => 'Keep this.', 'version' => '0'])->assertRedirect();
        $before = $first->fresh()->getRawOriginal();
        $page = $this->get('/toll-troll/annotations/match/'.$first->id)->assertOk()->assertSee('Not captured')->assertDontSee('proposal input');
        $this->assertNull($page['evaluations'][0]['outcome']);
        $this->assertSame(['accept'], $page['evaluations'][0]['branches']);
        app(Annotation::class)->whereIn('dataset', ['match', 'proposal'])->toBase()->update(['case_group' => 'experiment']);
        $after = $first->fresh()->getRawOriginal();
        unset($before['case_group'], $after['case_group']);
        $this->assertEquals($before, $after);
        $grouped = $this->get('/toll-troll/annotations/match/'.$first->id)->assertOk()->assertSee('match input')->assertSee('proposal input')->assertDontSee('unrelated input');
        $this->assertSame(1, $grouped['cases']->total());
        $this->assertCount(2, $grouped['evaluations']);
        $this->assertSame('fail', $first->fresh()->label);
        $this->assertSame(1, $first->fresh()->version);
        $this->assertSame(1, DB::table('toll_troll_annotation_reviews')->count());

        $beforeRecapture = $first->fresh()->getRawOriginal();
        Event::dispatch(new AnnotationRequested('match', 'shared-key', new Context('Triage.', ['state' => 'match input']), Policy::bugReport(), caseGroup: 'experiment'));
        $this->assertEquals($beforeRecapture, $first->fresh()->getRawOriginal());
        $this->assertSame(3, app(Annotation::class)->count());
        $this->expectException(\InvalidArgumentException::class);
        Event::dispatch(new AnnotationRequested('match', 'shared-key', new Context('Triage.', ['state' => 'match input']), Policy::bugReport(), caseGroup: 'different-run'));
    }

    public function test_numeric_looking_case_keys_keep_distinct_revisions_and_navigation(): void
    {
        $this->actingAs(new GenericUser(['id' => 7]));
        Gate::define('review-toll-troll-annotations', fn () => true);
        foreach (['1', '01'] as $key) {
            Event::dispatch(new AnnotationRequested('support', $key, new Context('Triage.', ['state' => 'Case '.$key]), Policy::bugReport()));
        }
        $first = app(Annotation::class)->where('sample_key', '1')->sole();
        $second = app(Annotation::class)->where('sample_key', '01')->sole();
        $url = '/toll-troll/annotations/support/'.$second->id;
        $page = $this->get($url)->assertOk();
        $signature = hash('sha256', collect([$second->id])->toJson());
        $this->assertSame($signature, $page['caseSignature']);
        $this->assertSame('/toll-troll/annotations/support/'.$first->id, parse_url($page['nextUrl'], PHP_URL_PATH));
        $this->post($url, ['case_signature' => $signature, 'review_version' => '0',
            'decisions' => [$second->id => ['label' => 'pass', 'version' => '0']],
        ])->assertRedirect('/toll-troll/annotations/support/'.$first->id);
        $this->assertSame('pass', $second->fresh()->label);
        $this->assertNull($first->fresh()->label);
    }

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

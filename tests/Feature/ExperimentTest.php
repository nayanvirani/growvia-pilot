<?php

namespace Tests\Feature;

use App\Ai\Prompts;
use App\Models\AiUsage;
use App\Models\Campaign;
use App\Models\Experiment;
use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExperimentTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_test_goes_from_idea_to_result_and_the_ai_reads_it(): void
    {
        $this->travelTo('2026-06-10 12:00:00');
        [$user, $tenant] = $this->workspace();
        $campaign = $this->inTenant($tenant, fn () => Campaign::create(['name' => 'Summer', 'channel' => 'Facebook', 'objective' => 'Clicks']));
        $post = fn (string $path, array $body = []) => $this->as($user, $tenant)->postJson("/api/experiments{$path}", $body);

        // Without an AI provider there are simple ideas, and the same ones are not added twice.
        $post('/suggest', ['campaign_id' => $campaign->id])->assertCreated()->assertJsonPath('added', 3);
        $post('/suggest', ['campaign_id' => $campaign->id])->assertCreated()->assertJsonPath('added', 0);
        $post('', ['idea' => 'Shorter titles', 'watch' => 'Orders'])->assertCreated();
        $post('', ['idea' => 'shorter TITLES'])->assertCreated()->assertJsonPath('added', 0);
        $this->as($user, $tenant)->getJson("/api/experiments?campaign={$campaign->id}")->assertOk()->assertJsonCount(3, 'ideas');
        $this->as($user, $tenant)->getJson('/api/experiments')->assertOk()->assertJsonCount(4, 'ideas')->assertJsonPath('ideas.0.idea', 'Shorter titles');

        $id = $this->inTenant($tenant, fn () => Experiment::where('idea', 'Shorter titles')->value('id'));
        $post("/{$id}/finish", ['result' => 'better'])->assertUnprocessable();
        $post("/{$id}/start", ['days' => 5])->assertUnprocessable();
        $post("/{$id}/start", ['days' => 14])->assertOk()->assertJsonPath('ends_on', '2026-06-24');
        $post("/{$id}/start", ['days' => 7])->assertUnprocessable();
        $task = fn () => $this->inTenant($tenant, fn () => Task::sole());
        $this->assertSame(['See how the test went: Shorter titles', 'Look at: Orders', 'open', '2026-06-24'], [$task()->title, $task()->details, $task()->status, $task()->due_on->toDateString()]);

        $request = fn () => $this->inTenant($tenant, fn () => app(Prompts::class)->content('social_caption', 'Facebook', 'Write')->prompt);
        $this->assertStringNotContainsString('Shorter titles', $request());
        $post("/{$id}/finish", ['result' => 'nice'])->assertUnprocessable();
        $post("/{$id}/finish", ['result' => 'worse', 'learned' => 'Fewer people clicked'])->assertOk();
        $this->assertSame('done', $task()->status);
        $this->assertStringContainsString('"tried":[{"idea":"Shorter titles","result":"worse","learned":"Fewer people clicked"}]', $request());
        $post("/{$id}/finish", ['result' => 'better'])->assertOk()->assertJsonPath('result', 'better');

        // What was learned stays when the campaign goes.
        $this->inTenant($tenant, function () use ($campaign) {
            $campaign->delete();
            $this->assertSame(4, Experiment::count());
            $this->assertSame(2, AiUsage::where('task', 'experiments')->count());
        });
    }

    public function test_removing_a_running_test_removes_its_reminder(): void
    {
        [$user, $tenant] = $this->workspace();
        $id = $this->inTenant($tenant, fn () => Experiment::create(['idea' => 'A'])->id);
        $this->as($user, $tenant)->postJson("/api/experiments/{$id}/start", ['days' => 7])->assertOk();
        $this->as($user, $tenant)->deleteJson("/api/experiments/{$id}")->assertNoContent();
        $this->assertSame([0, 0], $this->inTenant($tenant, fn () => [Experiment::count(), Task::count()]));

        [, $theirs] = $this->workspace();
        $campaign = $this->inTenant($theirs, fn () => Campaign::create(['name' => 'C', 'channel' => 'x', 'objective' => 'o'])->id);
        foreach (['', '/suggest'] as $path) {
            $this->as($user, $tenant)->postJson("/api/experiments{$path}", ['idea' => 'A', 'campaign_id' => $campaign])->assertNotFound();
        }
    }
}

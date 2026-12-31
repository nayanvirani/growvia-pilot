<?php

namespace Tests\Feature;

use App\Billing\LimitReached;
use App\Billing\PlanLimits;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspaces;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgencyTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, User, Tenant, Tenant} Two owners of an agency, and a client that both can open */
    private function agency(): array
    {
        [$boss, $agency] = $this->workspace('Agency');
        $agency->update(['plan_id' => Plan::where('slug', 'agency')->value('id')]);
        $partner = User::factory()->create();
        $agency->users()->attach($partner->id, ['role' => 'owner']);

        return [$boss, $partner, $agency, app(Workspaces::class)->addClient($agency->refresh(), 'Client')];
    }

    public function test_someone_removed_from_the_agency_loses_its_clients_too(): void
    {
        [$boss, $partner, $agency, $client] = $this->agency();
        $this->as($partner, $client)->getJson('/api/home')->assertOk();
        $this->as($boss, $agency)->deleteJson("/api/workspace/members/{$partner->id}")->assertSuccessful();
        $this->as($partner, $agency)->getJson('/api/home')->assertForbidden();
        $this->as($partner, $client)->getJson('/api/home')->assertForbidden();
    }

    public function test_leaving_and_a_smaller_role_count_for_the_clients_and_a_client_keeps_an_owner(): void
    {
        [$boss, $partner, $agency, $client] = $this->agency();
        $this->as($boss, $agency)->patchJson("/api/workspace/members/{$partner->id}", ['role' => 'readonly'])->assertNoContent();
        $this->as($partner, $client)->postJson('/api/tasks', ['title' => 'x'])->assertForbidden();
        $this->as($boss, $agency)->patchJson("/api/workspace/members/{$partner->id}", ['role' => 'owner'])->assertNoContent();

        // Only the partner owns the client now. When they leave the agency, the other owner gets it.
        $client->users()->detach($boss->id);
        $client->users()->updateExistingPivot($partner->id, ['role' => 'owner']);
        app(Workspaces::class)->leave($partner, $agency);
        $this->as($partner, $client)->getJson('/api/home')->assertForbidden();
        $this->as($boss, $client)->getJson('/api/home')->assertOk();
        $this->as($boss, $agency)->deleteJson("/api/workspace/members/{$boss->id}")->assertUnprocessable();
    }

    public function test_people_of_the_client_are_not_changed_by_the_agency_team(): void
    {
        [$boss, $partner, $agency, $client] = $this->agency();
        $person = User::factory()->create();
        $client->users()->attach($person->id, ['role' => 'marketer']);
        $this->as($boss, $agency)->deleteJson("/api/workspace/members/{$partner->id}")->assertSuccessful();
        $this->as($person, $client)->getJson('/api/home')->assertOk();
        $this->as($person, $client)->getJson('/api/people')->assertOk()->assertJsonFragment(['name' => $boss->name, 'manager' => true])->assertJsonMissing(['email' => $boss->email]);
    }

    public function test_a_client_cannot_use_more_credits_than_the_agency_allows(): void
    {
        [$boss, $partner, $agency, $client] = $this->agency();
        $other = app(Workspaces::class)->addClient($agency, 'Other');
        $this->as($boss, $agency)->putJson("/api/clients/{$client->id}/limit", ['credit_limit' => 3])->assertNoContent();
        $spend = fn (Tenant $t, int $n) => $this->inTenant($t->fresh(), fn () => app(PlanLimits::class)->spend($n, ['task' => 'x']));
        $spend($other, 5);
        $spend($client, 2);
        $this->inTenant($client->fresh(), function () {
            $limits = app(PlanLimits::class);
            $this->assertSame(1, $limits->left('ai_credits'));
            $row = collect($limits->summary())->firstWhere('key', 'ai_credits');
            $this->assertSame([2, 3], [$row['used'], $row['limit']]);
        });
        $this->as($boss, $agency)->getJson('/api/clients')->assertJsonPath('clients.0.credits', 2)->assertJsonPath('clients.0.credit_limit', 3)->assertJsonPath('clients.1.credits', 5);
        $this->assertThrows(fn () => $spend($client, 2), LimitReached::class, 'Ask your agency');
        $this->as($boss, $client)->putJson("/api/clients/{$client->id}/limit", ['credit_limit' => null])->assertNotFound();
        $this->as($boss, $agency)->putJson("/api/clients/{$client->id}/limit", ['credit_limit' => null])->assertNoContent();
        $spend($client, 2);
    }
}

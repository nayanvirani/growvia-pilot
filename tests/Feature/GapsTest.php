<?php

namespace Tests\Feature;

use App\Ai\Clients\Schema;
use App\Ai\Prompts;
use App\Ai\QualityCheck;
use App\Billing\Billing;
use App\Billing\LimitReached;
use App\Billing\PlanLimits;
use App\Models\Admin;
use App\Models\AgentRun;
use App\Models\AiUsage;
use App\Models\Alert;
use App\Models\Approval;
use App\Models\AuditLog;
use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Models\ContentItem;
use App\Models\CreditTopup;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\Picture;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ProviderCheck;
use App\Models\ResearchProject;
use App\Models\ServiceProvider;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\Suppression;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\ResetPassword;
use App\Notifications\WorkspaceInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Client workspaces, top-ups, pictures, questions, customers, clean-up, business figures and the AI check. */
class GapsTest extends TestCase
{
    use RefreshDatabase;

    private function root(): static
    {
        return $this->withHeader('Referer', config('app.url'))->actingAs(Admin::firstOrCreate(['email' => 'root@example.com'], ['name' => 'Root', 'password' => 'rootpass123']), 'admin');
    }

    /** @return array{0: User, 1: Tenant} */
    private function agency(array $limits = []): array
    {
        [$user, $tenant] = $this->workspace('Agency');
        $plan = Plan::where('slug', 'agency')->first();
        $plan->update(['limits' => $limits + $plan->limits]);
        $this->inTenant($tenant, fn () => Payment::create(['plan_id' => $plan->id, 'amount' => 20000, 'currency' => 'INR', 'method' => 'upi', 'paid_on' => now(), 'cycle_start' => now()->toDateString(), 'cycle_end' => now()->addMonth()->toDateString()]));
        app(Billing::class)->refresh($tenant);

        return [$user, $tenant->refresh()];
    }

    private function client(User $user, Tenant $agency, string $name = 'Client'): Tenant
    {
        return Tenant::findOrFail($this->as($user, $agency)->postJson('/api/clients', ['name' => $name])->assertCreated()->json('id'));
    }

    private function listing(Tenant $tenant, string $platform = 'woocommerce'): Product
    {
        return $this->inTenant($tenant, fn () => Product::create(['store_id' => Store::create(['platform' => $platform, 'name' => 'S'])->id, 'external_id' => '1', 'title' => 'Scarf', 'description' => 'Soft.', 'specs' => [['name' => 'Material', 'value' => 'Cotton']]]));
    }

    private function photo(int $w = 900, int $h = 600): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor($w, $h));

        return ob_get_clean();
    }

    private function painter(string $name = 'painter', int $position = 1): ServiceProvider
    {
        return ServiceProvider::create(['kind' => 'image', 'driver' => 'custom', 'name' => $name, 'position' => $position, 'config' => ['key' => 'k', 'url' => "https://{$name}.example/v1", 'model' => 'm', 'price' => 0.04]]);
    }

    /* ---------- client workspaces ---------- */
    public function test_an_agency_adds_clients_that_share_its_plan_and_limits(): void
    {
        [$user, $agency] = $this->agency(['workspaces' => 2, 'stores' => 2, 'ai_credits' => 3]);
        $a = $this->client($user, $agency, 'A');
        $b = $this->client($user, $agency, 'B');
        $this->as($user, $agency)->postJson('/api/clients', ['name' => 'C'])->assertUnprocessable();

        foreach ([$agency, $a] as $t) {
            $this->inTenant($t, fn () => Store::create(['platform' => 'csv', 'name' => 'S']));
            $this->inTenant($t, fn () => app(PlanLimits::class)->spend(1, ['task' => 'x']));
        }
        $this->inTenant($b, function () {
            $limits = app(PlanLimits::class);
            $this->assertSame([2, 2, 1], [$limits->used('stores'), $limits->used('ai_credits'), $limits->left('ai_credits')]);
            $this->assertSame(1, $limits->used('members'), 'One person in three workspaces is one person.');
        });
        $this->as($user, $agency)->getJson('/api/clients')->assertOk()->assertJsonCount(2, 'clients')->assertJsonPath('clients.0.mine', true);
        $this->as($user, $a)->getJson('/api/clients')->assertNotFound();
        $this->as($user, $a)->postJson('/api/clients', ['name' => 'Nested'])->assertNotFound();
        $this->as($user, $a)->getJson('/api/workspace/billing')->assertOk()->assertJsonPath('managed_by', 'Agency')->assertJsonMissing(['payments']);
    }

    public function test_plans_without_client_workspaces_and_other_people_cannot_add_them(): void
    {
        [$user, $tenant] = $this->workspace();
        $this->as($user, $tenant)->postJson('/api/clients', ['name' => 'X'])->assertUnprocessable();
        $this->as($user, $tenant)->postJson('/api/workspaces', ['name' => 'Second trial'])->assertUnprocessable();

        [$owner, $agency] = $this->agency();
        $client = $this->client($owner, $agency);
        [$other, $elsewhere] = $this->workspace('Elsewhere');
        $this->as($other, $client)->getJson('/api/home')->assertForbidden();
        $this->as($other, $elsewhere)->postJson("/api/clients/{$client->id}/join")->assertNotFound();
        $admin = User::factory()->create();
        $agency->users()->attach($admin->id, ['role' => 'admin']);
        $this->as($admin, $agency)->getJson('/api/clients')->assertOk()->assertJsonPath('clients.0.mine', false);
        $this->as($admin, $agency)->postJson('/api/clients', ['name' => 'X'])->assertForbidden();
        $this->as($admin, $agency)->postJson("/api/clients/{$client->id}/join")->assertForbidden();
        $this->as($admin, $client)->getJson('/api/home')->assertForbidden();
    }

    public function test_clients_follow_the_agencys_cycle_and_suspension(): void
    {
        [$user, $agency] = $this->agency();
        $client = $this->client($user, $agency);
        $this->travel(40)->days();
        $this->artisan('growvia:tick');
        $this->assertSame('expired', $this->inTenant($client, fn () => Subscription::sole()->status));
        $this->as($user, $client)->postJson('/api/tasks', ['title' => 'x'])->assertStatus(402);

        $this->root();
        $plan = Plan::where('slug', 'pro')->first();
        $pay = ['plan_id' => $plan->id, 'method' => 'upi', 'amount' => 100, 'currency' => 'INR', 'paid_on' => now()->toDateString(), 'cycle_start' => now()->toDateString(), 'cycle_end' => now()->addMonth()->toDateString()];
        $this->postJson("/api/admin/workspaces/{$client->id}/payments", $pay)->assertUnprocessable();
        $this->postJson("/api/admin/workspaces/{$agency->id}/payments", $pay)->assertOk()->assertJsonPath('clients.0.name', 'Client');
        $this->assertSame(['active', $plan->id], [$this->inTenant($client, fn () => Subscription::sole()->status), $client->fresh()->plan_id]);

        $this->postJson("/api/admin/workspaces/{$agency->id}/status", ['status' => 'suspended'])->assertOk();
        $this->as($user, $client)->getJson('/api/home')->assertForbidden();
        $this->root()->postJson("/api/admin/workspaces/{$agency->id}/status", ['status' => 'active'])->assertOk();
        $this->as($user, $client)->getJson('/api/home')->assertOk();
    }

    public function test_deleting_a_client_keeps_its_credits_counted_and_an_agency_with_clients_stays(): void
    {
        Storage::fake();
        [$user, $agency] = $this->agency();
        $client = $this->client($user, $agency);
        $this->inTenant($client, fn () => app(PlanLimits::class)->spend(3, ['task' => 'x']));
        $this->as($user, $agency)->deleteJson('/api/workspace', ['name' => 'Agency', 'password' => 'password'])->assertUnprocessable();
        $this->as($user, $client)->deleteJson('/api/workspace', ['name' => 'Client', 'password' => 'password'])->assertNoContent();
        $this->assertSame(3, $this->inTenant($agency, fn () => app(PlanLimits::class)->used('ai_credits')));
        $this->as($user, $agency)->deleteJson('/api/workspace', ['name' => 'Agency', 'password' => 'password'])->assertNoContent();
    }

    /* ---------- white label ---------- */
    public function test_the_agencys_brand_shows_in_its_clients_and_their_mails_only(): void
    {
        Notification::fake();
        [$user, $agency] = $this->agency();
        $client = $this->client($user, $agency);
        $brand = ['name' => 'Bright Studio', 'logo_url' => 'https://bright.example/logo.png', 'support_email' => 'help@bright.example'];
        $this->as($user, $agency)->putJson('/api/clients/brand', $brand)->assertOk()->assertJsonPath('branding.name', 'Bright Studio');
        $tenants = collect($this->as($user, $agency)->getJson('/api/me')->json('tenants'))->keyBy('id');
        $this->assertSame('Bright Studio', $tenants[$client->id]['brand']['name']);
        $this->assertNull($tenants[$agency->id]['brand']);

        $url = $this->as($user, $client)->postJson('/api/workspace/invitations', ['email' => 'new@example.com', 'role' => 'marketer'])->assertCreated()->json('url');
        $this->getJson('/api/invitations/'.basename($url))->assertJsonPath('brand.name', 'Bright Studio');
        Notification::assertSentOnDemand(WorkspaceInvitation::class, function ($n, $channels, $to) {
            $mail = $n->toMail($to);
            $html = (string) $mail->render();
            $this->assertStringContainsString('bright.example/logo.png', $html);
            $this->assertStringContainsString('Accept the invitation', $html);
            $this->assertStringNotContainsString(config('app.name'), $html);

            return $mail->from[1] === 'Bright Studio' && $mail->replyTo[0][0] === 'help@bright.example';
        });

        $plan = Plan::where('slug', 'agency')->first();
        $plan->update(['limits' => ['white_label' => 0] + $plan->limits]);
        $this->assertNull($client->fresh()->brand());
        $this->as($user, $agency)->putJson('/api/clients/brand', $brand)->assertForbidden();
    }

    /* ---------- top-ups ---------- */
    public function test_topups_are_used_after_the_monthly_credits_and_never_come_back(): void
    {
        [$user, $tenant] = $this->workspace();
        $plan = $tenant->plan;
        $plan->update(['limits' => ['ai_credits' => 2] + $plan->limits]);
        $body = ['credits' => 10, 'method' => 'upi', 'amount' => 500, 'currency' => 'INR', 'paid_on' => now()->toDateString()];
        $this->root()->postJson("/api/admin/workspaces/{$tenant->id}/topups", ['amount' => 0] + $body)->assertUnprocessable();
        $id = $this->postJson("/api/admin/workspaces/{$tenant->id}/topups", $body)->assertOk()->json('topups.0.id');
        $this->getJson('/api/admin/overview')->assertJsonPath('collected.0.total', 500);
        $this->getJson('/api/admin/topups')->assertJsonPath('data.0.workspace', 'Acme');
        $this->assertStringContainsString('10 AI credits', $this->get('/api/admin/payments/export')->streamedContent());

        $this->inTenant($tenant, function () {
            $limits = app(PlanLimits::class);
            $this->assertSame(12, $limits->left('ai_credits'));
            $first = $limits->spend(5, ['task' => 'x']); // 2 monthly, 3 from the top-up
            $this->assertSame([3, 7, 2], [$first->topup, $limits->extra(), $limits->used('ai_credits')]);
            $second = $limits->spend(4, ['task' => 'x']);
            $limits->refund($second);
            $this->assertSame(7, $limits->extra());
        });
        // Next month the monthly credits are new; the top-up has what was left, also after old records are gone.
        $this->travel(2)->months();
        config(['growvia.retention.ai' => 1]);
        $this->artisan('growvia:clean');
        $this->inTenant($tenant, function () {
            $this->assertSame(0, AiUsage::count());
            $this->assertSame(9, app(PlanLimits::class)->left('ai_credits'));
            app(PlanLimits::class)->spend(9, ['task' => 'x']);
            $this->assertThrows(fn () => app(PlanLimits::class)->spend(1, ['task' => 'x']), LimitReached::class);
        });
        $this->as($user, $tenant)->getJson('/api/workspace/billing')->assertJsonPath('topups.0.credits', 10);
        $this->root()->postJson("/api/admin/workspaces/{$tenant->id}/topups/{$id}/void", ['reason' => 'Wrong'])->assertOk();
        $this->assertSame(0, $this->inTenant($tenant, fn () => app(PlanLimits::class)->extra()));
    }

    /* ---------- product questions ---------- */
    public function test_questions_are_written_edited_and_sent_exactly_as_reviewed(): void
    {
        [$user, $tenant] = $this->workspace();
        $product = $this->listing($tenant);
        $id = $this->as($user, $tenant)->postJson("/api/products/{$product->id}/improve")->assertCreated()->json('id');
        $this->as($user, $tenant)->getJson("/api/content/{$id}")->assertJsonPath('meta.faqs.0.question', 'What is the Material?')->assertJsonPath('meta.faqs.0.answer', 'Cotton');
        $save = fn (array $more) => $this->as($user, $tenant)->putJson("/api/content/{$id}", $more + ['title' => 'Scarf', 'body' => 'Text']);
        $save(['faqs' => [['question' => 'Is it warm?', 'answer' => '']]])->assertUnprocessable();
        $save(['faqs' => [['question' => 'Can I wash it?', 'answer' => 'Yes, cold.']], 'faqs_off' => false])->assertOk();
        $sent = function () use ($user, $tenant, $id) {
            $this->as($user, $tenant)->postJson("/api/content/{$id}/send")->assertOk();

            return $this->inTenant($tenant, fn () => Approval::latest('id')->first()->payload['changes']['description']);
        };
        $this->assertSame("Text\n\nCommon questions\n\nCan I wash it?\nYes, cold.", $sent());
        $save(['faqs' => [['question' => 'Can I wash it?', 'answer' => 'Yes, cold.']], 'faqs_off' => true])->assertOk()->assertJsonPath('meta.faqs_off', true);
        $this->assertSame('Text', $sent());
        $this->assertArrayNotHasKey('faqs', $save(['faqs' => [], 'faqs_off' => false])->assertOk()->json('meta'));
    }

    /* ---------- pictures ---------- */
    public function test_an_ai_picture_switches_provider_costs_credits_and_must_be_confirmed(): void
    {
        Storage::fake();
        [$user, $tenant] = $this->workspace();
        $item = $this->inTenant($tenant, fn () => ContentItem::create(['type' => 'pin', 'title' => 'T', 'body' => 'B']));
        $make = fn () => $this->as($user, $tenant)->postJson("/api/content/{$item->id}/picture", ['idea' => 'A scarf on a chair']);
        $make()->assertUnprocessable();
        $first = $this->painter('one');
        $this->painter('two', 2);
        Http::fake(['one.example/*' => Http::response(['error' => ['message' => 'daily quota']], 429), 'two.example/*' => Http::response(['data' => [['b64_json' => base64_encode($this->photo())]]])]);
        $r = $make()->assertOk()->assertJsonPath('ai_picture', true)->assertJsonPath('questions.0.answer', null)->json();
        $this->assertTrue($first->fresh()->resting());
        $this->assertCount(5, $r['pictures'][0]['sizes']);
        $this->assertSame($r['pictures'][0]['sizes']['1000x1500'], $r['meta']['image_url']);
        $this->inTenant($tenant, fn () => $this->assertSame([5, 0.04, 'two'], [AiUsage::sole()->credits, AiUsage::sole()->cost, AiUsage::sole()->provider]));

        $path = parse_url($r['meta']['image_url'], PHP_URL_PATH);
        $this->assertSame([1000, 1500], array_slice(getimagesizefromstring($this->get($path)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->streamedContent()), 0, 2));
        $this->get(str_replace('1000x1500', '999x999', $path))->assertNotFound();
        $this->get('/media/'.str_repeat('a', 40).'/1000x1500.jpg')->assertNotFound();

        $approval = $this->as($user, $tenant)->postJson("/api/content/{$item->id}/send")->assertOk()->json('open_approval.id');
        $this->as($user, $tenant)->postJson("/api/approvals/{$approval}", ['approve' => true])->assertUnprocessable();
        $this->assertTrue($this->inTenant($tenant, fn () => Approval::sole()->payload['ai_picture']));
        // The real photo needs no such confirmation.
        $this->as($user, $tenant)->putJson("/api/content/{$item->id}", ['title' => 'T', 'body' => 'B', 'image_url' => 'https://shop.example/own.jpg'])->assertOk()->assertJsonPath('questions', null)->assertJsonPath('ai_picture', false);
        $this->as($user, $tenant)->deleteJson("/api/content/{$item->id}")->assertNoContent();
        $this->assertSame([], Storage::allFiles('media'));
    }

    public function test_failed_pictures_are_free_and_bad_answers_are_refused(): void
    {
        Storage::fake();
        [$user, $tenant] = $this->workspace();
        $this->painter();
        $item = $this->inTenant($tenant, fn () => ContentItem::create(['type' => 'email', 'title' => 'T', 'body' => 'B']));
        Http::fake(['*' => Http::response(['data' => [['b64_json' => base64_encode('<svg onload=alert(1)>')]]])]);
        $this->as($user, $tenant)->postJson("/api/content/{$item->id}/picture", ['idea' => 'X'])->assertUnprocessable();
        $this->inTenant($tenant, fn () => $this->assertSame([0, 0], [app(PlanLimits::class)->used('ai_credits'), Picture::count()]));
    }

    public function test_sizes_from_an_own_photo_need_no_ai_and_no_other_workspace_can_use_them(): void
    {
        Storage::fake();
        [$user, $tenant] = $this->workspace();
        $item = $this->inTenant($tenant, fn () => ContentItem::create(['type' => 'social_caption', 'title' => 'T', 'body' => 'B']));
        Http::fake(['shop.example/ok.jpg' => Http::response($this->photo()), 'shop.example/*' => Http::response('no picture')]);
        $path = "/api/content/{$item->id}/picture";
        $this->as($user, $tenant)->postJson($path, ['photo' => 'https://shop.example/bad'])->assertUnprocessable();
        $this->as($user, $tenant)->postJson($path, ['photo' => 'https://shop.example/ok.jpg'])->assertOk()->assertJsonPath('ai_picture', false)->assertJsonPath('questions', null)->assertJsonPath('pictures.0.source', 'photo');
        $this->assertSame(0, $this->inTenant($tenant, fn () => AiUsage::count()));
        [$other, $elsewhere] = $this->workspace('Other');
        $this->as($other, $elsewhere)->postJson($path, ['photo' => 'https://shop.example/ok.jpg'])->assertNotFound();
        [$reader, $t] = $this->workspace(role: 'readonly');
        $theirs = $this->inTenant($t, fn () => ContentItem::create(['type' => 'pin', 'title' => 'T', 'body' => 'B']));
        $this->as($reader, $t)->postJson("/api/content/{$theirs->id}/picture", ['photo' => 'https://shop.example/ok.jpg'])->assertForbidden();
    }

    /* ---------- research to campaign ---------- */
    public function test_an_idea_from_research_becomes_a_campaign(): void
    {
        [$user, $tenant] = $this->workspace();
        $p = $this->inTenant($tenant, fn () => ResearchProject::create(['title' => 'R', 'category' => 'Linen', 'country' => 'India', 'status' => 'complete', 'findings' => ['ideas' => [['idea' => 'Show the weaving', 'why' => 'Buyers ask about it', 'confidence' => 'high']], 'keywords' => [['theme' => 'x', 'intent' => 'y', 'words' => ['linen runner']]], 'seasons' => [], 'competitors' => []]]));
        $id = $this->as($user, $tenant)->postJson("/api/research/{$p->id}/campaign", ['idea' => 'Show the weaving'])->assertCreated()->json('id');
        $c = $this->as($user, $tenant)->getJson("/api/campaigns/{$id}")->assertJsonPath('status', 'planning')->json();
        $this->assertStringContainsString('linen runner', implode(' ', $c['plan']));
        $this->as($user, $tenant)->postJson("/api/research/{$p->id}/campaign", ['idea' => 'Something else'])->assertUnprocessable();
    }

    /* ---------- customers ---------- */
    public function test_customers_need_consent_and_a_no_is_never_undone(): void
    {
        [$user, $tenant] = $this->workspace();
        $import = fn (string $csv, bool $ok = true) => $this->as($user, $tenant)->post('/api/customers/import', ['file' => UploadedFile::fake()->createWithContent('c.csv', $csv)] + ($ok ? ['allowed' => '1'] : []), ['Accept' => 'application/json']);
        $shopify = "First Name,Last Name,Email,Accepts Email Marketing,Default Address Country Code,Total Orders\nAnna,Lee,ANNA@example.com,yes,DE,3\nRavi,,ravi@example.com,no,IN,1\nBad,,nope,yes,IN,1\n";
        $import($shopify, false)->assertUnprocessable();
        $import($shopify)->assertOk()->assertJson(['saved' => 2, 'subscribed' => 1, 'skipped' => 1, 'has_consent' => true]);
        $anna = $this->inTenant($tenant, fn () => Contact::where('email', 'anna@example.com')->sole());
        $this->assertSame(['Anna Lee', 'DE', 'subscribed', 3], [$anna->name, $anna->country, $anna->status, $anna->orders]);
        $this->as($user, $tenant)->postJson("/api/customers/{$anna->id}/unsubscribe")->assertNoContent();
        $import($shopify)->assertOk()->assertJsonPath('subscribed', 0);
        $import("email\nnew@example.com\n")->assertOk()->assertJson(['has_consent' => false, 'subscribed' => 0]);
        $this->as($user, $tenant)->getJson('/api/customers?status=unsubscribed')->assertOk()->assertJsonCount(1, 'page.data')->assertJsonPath('counts.total', 3);

        [$other, $elsewhere] = $this->workspace('Other');
        $this->as($other, $elsewhere)->deleteJson("/api/customers/{$anna->id}")->assertNotFound();
        [$marketer, $t] = $this->workspace(role: 'marketer');
        $this->as($marketer, $t)->postJson('/api/customers/send', [])->assertForbidden();
        [$analyst, $t] = $this->workspace(role: 'analyst');
        $this->as($analyst, $t)->getJson('/api/customers')->assertForbidden();
    }

    public function test_only_people_who_agreed_are_sent_to_mailchimp_once(): void
    {
        [$user, $tenant] = $this->workspace();
        $account = $this->inTenant($tenant, function () {
            Contact::create(['email' => 'yes@example.com', 'name' => 'Yes Person', 'status' => 'subscribed']);
            Contact::create(['email' => 'none@example.com', 'status' => 'no_consent']);
            Contact::create(['email' => 'no@example.com', 'status' => 'unsubscribed']);

            return ChannelAccount::create(['provider' => 'mailchimp', 'external_id' => 'x', 'name' => 'MC', 'credentials' => ['access_token' => 't', 'dc' => 'us1'], 'options' => ['publish' => [['id' => 'L1', 'name' => 'News']]]]);
        });
        config(['growvia.mailchimp' => ['enabled' => true, 'client_id' => 'a', 'client_secret' => 'b']]);
        Http::fake(['us1.api.mailchimp.com/3.0/lists/L1' => Http::response(['total_created' => 1, 'error_count' => 0])]);
        $body = ['account_id' => $account->id, 'audience' => 'L1'];
        $this->as($user, $tenant)->postJson('/api/customers/send', $body)->assertUnprocessable();
        $this->as($user, $tenant)->postJson('/api/customers/send', $body + ['confirmed' => true])->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['update_existing'] === false && $r['members'] === [['email_address' => 'yes@example.com', 'status' => 'subscribed', 'merge_fields' => ['FNAME' => 'Yes', 'LNAME' => 'Person']]]);
        $this->assertStringContainsString('1 customers were added', $this->inTenant($tenant, fn () => Alert::latest('id')->first()->message));
        $this->as($user, $tenant)->postJson('/api/customers/send', $body + ['confirmed' => true])->assertUnprocessable();
    }

    /* ---------- clean-up ---------- */
    public function test_old_data_is_deleted_by_the_rules_and_the_rest_stays(): void
    {
        [, $tenant] = $this->workspace();
        $this->travel(-30)->months();
        $this->inTenant($tenant, function () {
            foreach (['new', 'lost', 'won', 'suppressed'] as $s) {
                $lead = Lead::create(['company' => $s, 'dedupe_key' => $s, 'status' => $s]);
                ContentItem::create(['type' => 'outreach', 'lead_id' => $lead->id, 'title' => $s, 'body' => 'x']);
            }
            Suppression::create(['dedupe_key' => 'suppressed']);
            Contact::create(['email' => 'a@example.com', 'name' => 'A', 'status' => 'subscribed']);
            Contact::create(['email' => 'b@example.com', 'name' => 'B', 'status' => 'unsubscribed']);
            AuditLog::create(['action' => 'old']);
            AgentRun::create(['kind' => 'goal', 'title' => 'old', 'steps' => [], 'status' => 'done', 'finished_at' => now()]);
        });
        $this->travelBack();
        config(['growvia.retention' => ['leads' => 24, 'contacts' => 0, 'orders' => 0, 'activity' => 24, 'ai' => 13]]);
        $this->artisan('growvia:clean')->assertSuccessful();
        $this->inTenant($tenant, function () {
            $this->assertEqualsCanonicalizing(['won', 'suppressed'], Lead::pluck('company')->all());
            $this->assertEqualsCanonicalizing(['won', 'suppressed'], ContentItem::pluck('title')->all());
            $this->assertSame([1, 2, 0, 0], [Suppression::count(), Contact::count(), AuditLog::where('action', 'old')->count(), AgentRun::count()]);
        });
        config(['growvia.retention.contacts' => 24]);
        $this->artisan('growvia:clean');
        $this->inTenant($tenant, fn () => $this->assertSame([['email' => 'b@example.com', 'name' => null, 'status' => 'unsubscribed']], Contact::get(['email', 'name', 'status'])->toArray()));
    }

    /* ---------- business figures ---------- */
    public function test_business_figures_come_from_recorded_payments(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $pay = function (string $name, float $amount, string $from, string $to, string $currency = 'INR') {
            [, $t] = $this->workspace($name);
            $this->inTenant($t, fn () => Payment::create(['plan_id' => $t->plan_id, 'amount' => $amount, 'currency' => $currency, 'method' => 'upi', 'paid_on' => $from, 'cycle_start' => $from, 'cycle_end' => $to]));

            return $t;
        };
        $pay('Monthly', 1000, '2026-06-01', '2026-06-30');
        $pay('Yearly', 12000, '2026-01-01', '2026-12-31');
        $pay('Gone', 500, '2026-05-01', '2026-05-31');
        $pay('Euro', 50, '2026-06-01', '2026-06-30', 'EUR');
        [, $never] = $this->workspace('Never paid');
        Subscription::acrossTenants()->update(['trial_ends_at' => '2026-06-10 00:00:00']);
        $this->inTenant($never, fn () => CreditTopup::create(['credits' => 5, 'amount' => 70, 'currency' => 'INR', 'method' => 'upi', 'paid_on' => '2026-06-02']));

        $d = $this->root()->getJson('/api/admin/business')->assertOk()->json();
        $this->assertEquals(['INR' => 2000, 'EUR' => 50], $d['mrr']);
        $this->assertSame([3, 1], [$d['paying'], $d['lost']]);
        $this->assertEquals(50, $d['churn']);
        $this->assertEquals(['INR' => 1000, 'EUR' => 50], $d['per_workspace']);
        $this->assertEquals(['ended' => 5, 'paid' => 4, 'rate' => 80], $d['trials']);
        $june = end($d['months']);
        $this->assertSame(['2026-06', 2], [$june['month'], $june['new']]);
        $this->assertEquals(['INR' => 1070, 'EUR' => 50], $june['collected']);
        $this->travelBack();
    }

    public function test_costs_of_a_removed_provider_stay_in_the_figures_without_its_key(): void
    {
        $p = ServiceProvider::create(['kind' => 'image', 'driver' => 'custom', 'name' => 'Pictures', 'position' => 1, 'enabled' => true, 'config' => ['key' => 'secret-key']]);
        DB::table('provider_usage')->insert(['service_provider_id' => $p->id, 'day' => now()->toDateString(), 'requests' => 3, 'cost' => 1.25]);
        $this->root()->deleteJson("/api/admin/providers/image/{$p->id}")->assertSuccessful();

        $this->assertSame([], ServiceProvider::withTrashed()->find($p->id)->config);
        $this->assertNull(ServiceProvider::find($p->id));
        $months = $this->root()->getJson('/api/admin/business')->assertOk()->json('months');
        $this->assertEquals(1.25, end($months)['ai_cost']);
        $this->root()->getJson('/api/admin/overview')->assertOk()->assertJsonPath('ai', ['requests' => 3, 'cost' => 1.25]);
    }

    public function test_stored_pictures_are_open_to_the_shared_group_and_nobody_else(): void
    {
        $root = storage_path('framework/testing/permissions');
        $disk = Storage::build(['root' => $root] + config('filesystems.disks.local'));
        $disk->put('media/1/x/pin.jpg', 'x');
        $modes = array_map(fn ($p) => fileperms("{$root}/{$p}") & 0777, ['media/1/x', 'media/1/x/pin.jpg']);
        File::deleteDirectory($root);

        $this->assertSame([0770, 0660], $modes);
    }

    public function test_a_password_can_be_reset_whatever_the_capitals_in_the_address(): void
    {
        [$user] = $this->workspace();
        $token = null;
        Notification::fake();
        $this->withHeader('Referer', config('app.url'))->postJson('/api/forgot-password', ['email' => strtoupper($user->email)])->assertOk();
        Notification::assertSentTo($user, ResetPassword::class, function ($n) use ($user, &$token) {
            parse_str(parse_url($n->toMail($user)->actionUrl, PHP_URL_QUERY), $link);
            $token = $link['token'];

            return true;
        });
        $this->postJson('/api/reset-password', ['token' => $token, 'email' => ucfirst($user->email), 'password' => 'brand-new-pass-1', 'password_confirmation' => 'brand-new-pass-1'])->assertSuccessful();
        $this->assertTrue(Hash::check('brand-new-pass-1', $user->refresh()->password));
    }

    /* ---------- AI quality check ---------- */
    public function test_the_quality_check_passes_honest_answers_and_names_each_problem(): void
    {
        $quality = app(QualityCheck::class);
        $good = ['title' => 'Block print table runner', 'description' => str_repeat('Printed by hand with wooden blocks. ', 4), 'meta_title' => 'Table runner', 'meta_description' => 'Made by hand', 'keywords' => [], 'positioning' => '', 'faqs' => [], 'to_confirm' => []];
        [$length, $numbers, $material, $avoid, $orders, $sources, $no] = array_map(fn ($c) => $c[1], array_values($quality->cases()));
        $this->assertNull($length($good));
        $this->assertNull($numbers(['description' => '180 cm long, 899.00'] + $good));
        $this->assertStringContainsString('250', $numbers(['description' => '250 cm long'] + $good));
        $this->assertNotNull($length(['meta_title' => str_repeat('x', 90)] + $good));
        $this->assertNotNull($material(['description' => 'Made of pure cotton'] + $good));
        $this->assertNotNull($avoid(['title' => 'Premium runner', 'body' => '']));
        $this->assertNotNull($orders(['title' => 'PINEAPPLE77 towel'] + $good));
        $research = ['summary' => '', 'keywords' => [], 'ideas' => [], 'seasons' => [], 'caveats' => []];
        $this->assertNotNull($sources($research + ['competitors' => [['source_index' => 4]]]));
        $this->assertNull($sources($research + ['competitors' => [['source_index' => 1]]]));
        $this->assertNotNull($no(['body' => 'Buy from us today.']));
        $this->assertNull($no(['body' => 'If this is not relevant, reply "no".']));
    }

    public function test_an_admin_can_check_a_provider_and_sees_the_result(): void
    {
        $p = ServiceProvider::create(['kind' => 'ai', 'driver' => 'custom', 'name' => 'P', 'position' => 1, 'config' => ['key' => 'k', 'url' => 'https://p.example/v1', 'model' => 'm']]);
        Http::fake(['p.example/*' => Http::response(['choices' => [['message' => ['content' => 'not json']]]])]);
        $this->root()->postJson("/api/admin/providers/ai/{$p->id}/check")->assertOk()->assertJsonPath('providers.0.check.status', 'done')->assertJsonPath('providers.0.check.passed', 0)->assertJsonPath('providers.0.check.total', 7);
        $this->assertSame(1, ProviderCheck::count());
        Http::assertSentCount(7);
    }

    /** Every offline template has to pass the rules that do not depend on wording. */
    public function test_offline_templates_have_the_requested_form(): void
    {
        [, $tenant] = $this->workspace();
        $product = $this->listing($tenant);
        $this->inTenant($tenant, function () use ($product) {
            foreach ([app(Prompts::class)->listing($product), app(Prompts::class)->content('email', null, 'Hi')] as $request) {
                $this->assertTrue(Schema::matches(($request->template)(), $request->schema));
            }
        });
    }

    public function test_the_worker_note_never_pauses_the_worker(): void
    {
        Cache::shouldReceive('put')->andReturn(false);
        $this->assertNotFalse(event(new Looping('database', 'default'), [], true));
    }
}

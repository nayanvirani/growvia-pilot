<?php

namespace Tests\Feature;

use App\Agent\Agent;
use App\Ai\AiException;
use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Catalog\Catalog;
use App\Mail\FailoverTransport;
use App\Models\Admin;
use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\Product;
use App\Models\ServiceProvider;
use App\Models\Store;
use App\Models\Workflow;
use App\Notifications\PlatformNotice;
use App\Platform\Watch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

/** The one-click agent, and AI and e-mail providers taking over from each other. */
class AgentTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        FailoverTransport::$factory = null;
        parent::tearDown();
    }

    private function ai(string $name, int $position, array $more = []): ServiceProvider
    {
        return ServiceProvider::create($more + ['kind' => 'ai', 'driver' => 'custom', 'name' => $name, 'position' => $position, 'config' => ['key' => "k-{$name}", 'url' => "https://{$name}.example/v1", 'model' => 'm']]);
    }

    private function says(array $data)
    {
        return Http::response(['model' => 'm', 'choices' => [['message' => ['content' => json_encode($data)], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]]);
    }

    private function draft(): array
    {
        return ['title' => 'T', 'body' => 'B', 'hashtags' => [], 'image_idea' => '', 'to_confirm' => []];
    }

    private function ask($tenant)
    {
        return $this->inTenant($tenant, fn () => app(AiRouter::class)->run(app(Prompts::class)->content('email', null, 'Hi')));
    }

    public function test_one_click_setup_does_every_step_and_publishes_nothing(): void
    {
        Notification::fake();
        [$user, $tenant] = $this->workspace();
        Http::fake([
            'shop.example/products.json*' => Http::response(['products' => [['handle' => 'runner', 'title' => 'Table runner', 'body_html' => '<p>Cotton</p>', 'variants' => [['price' => '899', 'sku' => 'R1']], 'images' => [['src' => 'https://shop.example/r.jpg']], 'tags' => ['linen']]]]),
            'shop.example*' => Http::response('<title>Loom</title><meta name="description" content="Handmade table linen"><body>Hello</body>', 200, ['Content-Type' => 'text/html']),
        ]);
        $id = $this->as($user, $tenant)->postJson('/api/agent/setup', ['url' => 'shop.example'])->assertCreated()->json('id');
        $run = $this->as($user, $tenant)->getJson("/api/agent/runs/{$id}")->assertOk()->assertJsonPath('status', 'done')->json();
        $status = array_column($run['steps'], 'status', 'key');
        $this->assertCount(10, $status);
        foreach (['business', 'brand', 'market', 'keywords', 'listings', 'content', 'campaigns', 'automations'] as $key) {
            $this->assertSame('done', $status[$key], $key.': '.json_encode($run['steps']));
        }
        $this->assertSame('skipped', $status['buyers']);
        $this->inTenant($tenant, function () {
            $this->assertSame('Table runner', Product::sole()->title);
            $this->assertSame(2, Workflow::count());
            $this->assertGreaterThan(0, ContentItem::count());
            $this->assertSame(ContentItem::count(), Approval::where('status', 'pending')->count());
        });
        $this->assertNotNull($tenant->fresh()->onboarded_at);
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
        $this->as($user, $tenant)->postJson("/api/agent/runs/{$id}/steps/7/retry")->assertUnprocessable();
        $this->as($user, $tenant)->postJson("/api/agent/runs/{$id}/steps/6/retry")->assertOk()->assertJsonPath('status', 'done');
    }

    public function test_a_shop_that_cannot_be_read_does_not_stop_the_rest_when_words_are_given(): void
    {
        [$user, $tenant] = $this->workspace();
        Http::fake(['*' => Http::response('', 500)]);
        $id = $this->as($user, $tenant)->postJson('/api/agent/setup', ['url' => 'shop.example', 'about' => 'Handmade table linen'])->json('id');
        $steps = $this->as($user, $tenant)->getJson("/api/agent/runs/{$id}")->assertJsonPath('status', 'done')->json('steps');
        $this->assertSame(['done', 'skipped'], [$steps[0]['status'], $steps[5]['status']]);
    }

    public function test_the_switching_mailer_is_the_one_the_app_really_uses(): void
    {
        $this->assertStringContainsString("'default' => env('MAIL_MAILER', 'growvia')", file_get_contents(config_path('mail.php')));
        $this->assertStringNotContainsString('MAIL_MAILER', file_get_contents(base_path('.env.example')));
    }

    public function test_without_a_provider_mail_is_kept_in_its_own_log_at_any_log_level(): void
    {
        $file = storage_path('framework/testing/mail.log');
        @unlink($file);
        config(['mail.default' => 'growvia', 'logging.channels.mail.path' => $file, 'logging.channels.daily.level' => 'error']);
        Log::forgetChannel('mail');
        Mail::raw('Your link is here', fn ($m) => $m->to('a@shop.test')->subject('Hello'));
        $this->assertStringContainsString('Your link is here', file_get_contents($file));
        unlink($file);
    }

    public function test_products_without_photos_still_get_posts(): void
    {
        [$user, $tenant] = $this->workspace();
        $this->inTenant($tenant, function () {
            $store = Store::create(['platform' => 'csv', 'name' => 'File', 'currency' => 'INR', 'status' => 'connected']);
            app(Catalog::class)->saveProducts($store, [['external_id' => 'A', 'title' => 'Plain cotton napkins', 'price' => '99']], quiet: true);
        });
        $this->as($user, $tenant)->postJson('/api/agent/setup', ['about' => 'Napkins'])->assertCreated();
        $this->assertTrue($this->inTenant($tenant, fn () => ContentItem::where('type', 'social_caption')->exists()));
    }

    public function test_a_goal_becomes_a_plan_that_waits_for_the_owner(): void
    {
        [$user, $tenant] = $this->workspace();
        $id = $this->as($user, $tenant)->postJson('/api/agent/plan', ['goal' => 'More gift shops in Germany'])->assertCreated()->assertJsonPath('status', 'draft')->json('id');
        $this->assertSame(0, $this->inTenant($tenant, fn () => ContentItem::count()));
        $this->as($user, $tenant)->postJson("/api/agent/runs/{$id}/begin")->assertOk()->assertJsonPath('status', 'done');
        $this->as($user, $tenant)->postJson("/api/agent/runs/{$id}/begin")->assertUnprocessable();
    }

    public function test_only_one_run_at_a_time_and_stop_keeps_the_work(): void
    {
        [$user, $tenant] = $this->workspace();
        $run = $this->inTenant($tenant, fn () => AgentRun::create(['kind' => 'setup', 'title' => 'A', 'status' => 'paused', 'steps' => [['key' => 'brand', 'title' => 'Brand', 'status' => 'todo', 'note' => null]]]));
        $this->as($user, $tenant)->postJson('/api/agent/setup', ['about' => 'Linen'])->assertUnprocessable();
        $this->as($user, $tenant)->postJson("/api/agent/runs/{$run->id}/stop")->assertOk()->assertJsonPath('status', 'stopped');
        $this->as($user, $tenant)->postJson('/api/agent/setup', ['about' => 'Linen'])->assertCreated();
    }

    public function test_the_regular_run_follows_the_owners_rules(): void
    {
        [$user, $tenant] = $this->workspace();
        $tenant->update(['onboarded_at' => now(), 'agent_next_at' => now()->subMinute()]);
        $rules = ['mode' => 'suggest', 'schedule' => 'daily', 'max_credits' => 50, 'sources' => ['shop' => true, 'web' => false, 'directory' => false]];
        $this->as($user, $tenant)->putJson('/api/agent/rules', $rules)->assertOk()->assertJsonPath('rules.sources.web', false);
        $this->artisan('growvia:tick');
        $this->assertSame(0, $this->inTenant($tenant, fn () => AgentRun::count()), 'not due yet');
        $this->travel(2)->days();
        $this->artisan('growvia:tick');
        $this->assertSame(['results'], $this->inTenant($tenant, fn () => array_column(AgentRun::sole()->steps, 'key')));
    }

    public function test_the_next_ai_takes_over_at_a_limit_and_the_first_comes_back(): void
    {
        [, $tenant] = $this->workspace();
        [$one, $two] = [$this->ai('one', 1), $this->ai('two', 2)];
        $limited = true;
        Http::fake(['one.example/*' => function () use (&$limited) {
            return $limited ? Http::response(['error' => ['message' => 'Daily quota exceeded']], 429, ['Retry-After' => '7200']) : $this->says($this->draft());
        }, 'two.example/*' => $this->says($this->draft())]);
        $this->assertSame('two', $this->ask($tenant)->provider);
        $this->assertTrue($one->fresh()->resting());
        $this->ask($tenant);
        $this->assertCount(1, Http::recorded(fn ($r) => str_contains($r->url(), 'one.example')), 'a resting provider is not asked');
        $limited = false;
        $this->travel(3)->hours();
        $this->assertSame('one', $this->ask($tenant)->provider);
        $this->assertSame(2, (int) DB::table('provider_usage')->where('service_provider_id', $two->id)->sum('requests'));
        $this->assertTrue(DB::table('provider_events')->where('message', 'one is back in use')->exists());
    }

    public function test_own_daily_limits_and_bad_keys_switch_too(): void
    {
        Notification::fake();
        Admin::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'x']);
        [, $tenant] = $this->workspace();
        $this->ai('one', 1, ['daily_limit' => 1]);
        $bad = $this->ai('two', 2);
        $this->ai('three', 3);
        Http::fake(['two.example/*' => Http::response(['error' => ['message' => 'Invalid key']], 401), '*' => $this->says($this->draft())]);
        $this->assertSame(['one', 'three'], [$this->ask($tenant)->provider, $this->ask($tenant)->provider]);
        $this->assertSame('key or login rejected', $bad->fresh()->rest_reason);
        Notification::assertSentTimes(PlatformNotice::class, 1);
    }

    public function test_when_every_ai_rests_the_agent_waits_and_then_goes_on(): void
    {
        [, $tenant] = $this->workspace();
        $this->ai('one', 1);
        Http::fake(['*' => Http::response(['error' => ['message' => 'Rate limit']], 429, ['Retry-After' => '30'])]);
        try {
            $this->ask($tenant);
            $this->fail('expected a break');
        } catch (AiException $e) {
            $this->assertNotNull($e->retryAt);
        }
        config(['growvia.ai.when_resting' => 'template']);
        $this->assertNotEmpty($this->ask($tenant)->data['title']);
    }

    public function test_personal_data_stays_away_from_free_tiers_that_train(): void
    {
        [$user, $tenant] = $this->workspace();
        $this->ai('one', 1, ['config' => ['key' => 'k', 'url' => 'https://one.example/v1', 'model' => 'm', 'trains' => true]]);
        $this->ai('two', 2);
        Http::fake(['*' => $this->says(['subject' => 'S', 'body' => 'B'])]);
        $lead = $this->as($user, $tenant)->postJson('/api/leads', ['company' => 'C', 'source_url' => 'https://d.example/1'])->json('id');
        $this->as($user, $tenant)->postJson("/api/leads/{$lead}/message")->assertCreated();
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'one.example'));
    }

    public function test_with_only_a_free_tier_that_trains_customer_work_uses_a_template_instead_of_waiting_forever(): void
    {
        [$user, $tenant] = $this->workspace();
        $this->ai('one', 1, ['config' => ['key' => 'k', 'url' => 'https://one.example/v1', 'model' => 'm', 'trains' => true]]);
        Http::fake(['*' => $this->says($this->draft())]);
        $lead = $this->as($user, $tenant)->postJson('/api/leads', ['company' => 'Gift House', 'source_url' => 'https://d.example/1'])->json('id');
        $this->as($user, $tenant)->postJson("/api/leads/{$lead}/message")->assertCreated();
        Http::assertNothingSent();
        $this->assertSame('one', $this->ask($tenant)->provider);
        $this->assertContains('personal', array_column(Watch::problems(), 'key'));
    }

    public function test_the_super_admin_hears_once_about_credit_limits_and_a_full_stop(): void
    {
        Notification::fake();
        Admin::firstOrCreate(['email' => 'a@example.com'], ['name' => 'A', 'password' => 'secret-pass-1']);
        [, $tenant] = $this->workspace();
        $paid = $this->ai('paid', 1);
        $free = $this->ai('free', 2, ['monthly_limit' => 10]);
        Http::fake(['paid.example/*' => Http::response(['error' => ['message' => 'Insufficient credits']], 402), '*' => $this->says($this->draft())]);
        $sent = fn () => Notification::sent(Admin::first(), PlatformNotice::class)->map(fn ($n) => html_entity_decode(strip_tags((string) $n->toMail(Admin::first())->render())))->implode("\n");

        $this->assertSame('free', $this->ask($tenant)->provider);
        $this->assertStringContainsString('paid has no credit left', $sent());
        foreach (range(1, 7) as $i) {
            $this->ask($tenant);
        }
        $this->artisan('growvia:tick --sync');
        $this->artisan('growvia:tick --sync');
        $this->assertStringContainsString('free has used 8 of 10', $sent());
        Notification::assertSentTimes(PlatformNotice::class, 2);

        $this->ask($tenant);
        $this->ask($tenant);
        try {
            $this->ask($tenant);
            $this->fail('expected a break');
        } catch (AiException) {
        }
        $this->artisan('growvia:tick --sync');
        $this->assertStringContainsString('Every AI provider is resting', $sent());
        Notification::assertSentTimes(PlatformNotice::class, 3);
    }

    public function test_the_next_mail_provider_takes_over(): void
    {
        config(['mail.default' => 'growvia']);
        $make = fn ($name, $pos) => ServiceProvider::create(['kind' => 'mail', 'driver' => 'smtp', 'name' => $name, 'position' => $pos, 'config' => ['host' => "{$name}.example", 'port' => 587]]);
        [$one, $two] = [$make('one', 1), $make('two', 2)];
        $sent = [];
        FailoverTransport::$factory = function (ServiceProvider $p) use (&$sent): TransportInterface {
            return new class($p->name, $sent) extends AbstractTransport
            {
                public function __construct(private string $name, private array &$sent)
                {
                    parent::__construct();
                }

                public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
                {
                    if ($this->name === 'one') {
                        throw new UnexpectedResponseException('450 Daily sending limit exceeded', 450);
                    }
                    $this->sent[] = $this->name;

                    return parent::send($message, $envelope);
                }

                protected function doSend(SentMessage $message): void {}

                public function __toString(): string
                {
                    return 'test';
                }
            };
        };
        Mail::purge('growvia');
        Mail::raw('Hello', fn ($m) => $m->to('x@example.com')->subject('S'));
        $this->assertSame(['two'], $sent);
        $this->assertSame('limit reached', $one->fresh()->rest_reason);
        $this->assertFalse($two->fresh()->resting());
    }

    public function test_super_admin_manages_providers_without_seeing_keys(): void
    {
        $this->actingAs(Admin::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'x']), 'admin');
        $body = ['driver' => 'groq', 'config' => ['key' => 'secret-key', 'url' => 'https://api.groq.com/openai/v1', 'model' => 'm']];
        Http::fake(['*/models' => Http::response(['data' => [['id' => 'm'], ['id' => 'n']]]), '*' => $this->says(['ok' => true])]);
        $this->postJson('/api/admin/providers/ai/test', $body)->assertOk()->assertJsonPath('ok', true)->assertJsonPath('models', ['m', 'n']);
        $this->assertSame(0, ServiceProvider::count());
        $list = $this->postJson('/api/admin/providers/ai', $body)->assertOk()->assertJsonPath('providers.0.state', 'in_use')->assertDontSee('secret-key');
        $id = $list->json('providers.0.id');
        $change = ['driver' => 'groq', 'config' => ['url' => 'https://api.groq.com/openai/v1', 'model' => 'n']];
        $this->putJson("/api/admin/providers/ai/{$id}", $change)->assertOk();
        $this->assertSame('secret-key', ServiceProvider::sole()->config['key']);
        // A saved key never travels to a new address.
        $this->putJson("/api/admin/providers/ai/{$id}", ['config' => ['url' => 'https://evil.example/v1', 'model' => 'n']] + $change)->assertUnprocessable();
        $this->postJson('/api/admin/providers/ai/test', ['id' => $id, 'config' => ['url' => 'https://evil.example/v1', 'model' => 'n']] + $change)->assertUnprocessable();
        $this->putJson("/api/admin/providers/mail/{$id}", $change)->assertNotFound();
        $second = $this->postJson('/api/admin/providers/ai', ['name' => 'Second'] + $body)->json('providers.1.id');
        $this->putJson('/api/admin/providers/ai/order', ['ids' => [$second, $id]])->assertJsonPath('providers.0.name', 'Second');
        $this->postJson("/api/admin/providers/ai/{$second}/toggle", ['enabled' => false])->assertJsonPath('providers.1.state', 'in_use');
        $this->deleteJson("/api/admin/providers/ai/{$second}")->assertJsonCount(1, 'providers');
        $this->getJson('/api/admin/overview')->assertOk()->assertJsonPath('checklist.ai', 1);
    }
}

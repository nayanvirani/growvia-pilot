<?php

namespace Tests\Feature;

use App\Jobs\MailAnnouncement;
use App\Jobs\SendContacts;
use App\Models\Admin;
use App\Models\LegalText;
use App\Models\User;
use App\Notifications\ResetPassword;
use App\Notifications\TaskAssigned;
use App\Platform\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LegalTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = ['name' => 'A', 'email' => 'a@example.com', 'password' => 'secret-1234', 'workspace' => 'Shop'];

    private function admin(): static
    {
        return $this->actingAs(Admin::first() ?? Admin::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => 'secret-12345']), 'admin')->withHeader('Referer', config('app.url'));
    }

    private function publish(string $kind = 'terms', bool $ask = true, string $text = 'You may use the service.'): int
    {
        $this->admin()->postJson("/api/admin/legal/{$kind}", ['body' => str_repeat("{$text}\n", 20), 'ask_again' => $ask])->assertOk();

        return (int) LegalText::where('kind', $kind)->max('id');
    }

    public function test_visitors_read_the_texts_and_agree_when_they_sign_up(): void
    {
        $this->getJson('/api/legal/terms')->assertNotFound();
        [$terms, $privacy] = [$this->publish(), $this->publish('privacy')];
        $this->getJson('/api/legal/terms')->assertOk()->assertJsonPath('id', $terms)->assertJsonMissingPath('admin_id');
        $this->getJson('/api/options')->assertJsonPath('legal', ['privacy' => $privacy, 'terms' => $terms]);

        $this->postJson('/api/register', self::PERSON)->assertJsonValidationErrors('agree');
        $this->postJson('/api/register', self::PERSON + ['agree' => [$terms]])->assertJsonValidationErrors('agree');
        $this->assertSame(0, User::count());
        $this->postJson('/api/register', self::PERSON + ['agree' => [$terms, $privacy]])->assertOk()->assertJsonPath('agree', []);
        $this->assertSame(2, DB::table('legal_acceptances')->count());
    }

    public function test_people_are_asked_again_only_after_an_important_change(): void
    {
        [$user] = $this->workspace();
        $missing = fn () => $this->actingAs($user->fresh(), 'web')->getJson('/api/me')->json('agree');
        $this->assertSame([], $missing());
        $first = $this->publish(ask: false); // The first text always asks.
        $this->assertSame(['terms' => $first], $missing());
        $this->actingAs($user, 'web')->postJson('/api/agree')->assertJsonValidationErrors('agree');
        $this->actingAs($user, 'web')->postJson('/api/agree', ['agree' => [$first]])->assertOk()->assertJsonPath('agree', []);

        $this->publish(ask: false, text: 'You may use the service. Spelling was corrected.');
        $this->assertSame([], $missing());
        $third = $this->publish(ask: true, text: 'The price rules are new.');
        $this->assertSame(['terms' => $third], $missing());
        $this->actingAs($user, 'web')->postJson('/api/agree', ['agree' => [$first]])->assertJsonValidationErrors('agree');
        // A small correction after an important change shows the newest text, and agreeing to that is enough.
        $fourth = $this->publish(ask: false, text: 'The price rules are new, and clearer.');
        $this->assertSame(['terms' => $fourth], $missing());
        $this->actingAs($user, 'web')->postJson('/api/agree', ['agree' => [$fourth]])->assertOk();
        $this->assertSame([], $missing());
        $this->admin()->getJson('/api/admin/legal')->assertJsonPath('terms.agreed', 1)->assertJsonPath('people', 1)->assertJsonCount(4, 'terms.versions')->assertJsonPath('privacy', null);
        $this->admin()->getJson("/api/admin/legal/{$first}")->assertOk()->assertJsonPath('id', $first);
    }

    public function test_an_unfinished_or_unchanged_text_is_not_published(): void
    {
        $body = str_repeat('Rules of the service. ', 20);
        $this->admin()->postJson('/api/admin/legal/terms', ['body' => $body.'[Write here: your address]', 'ask_again' => true])->assertJsonValidationErrors('body');
        $this->postJson('/api/admin/legal/terms', ['body' => $body, 'ask_again' => true])->assertOk();
        $this->postJson('/api/admin/legal/terms', ['body' => $body, 'ask_again' => true])->assertJsonValidationErrors('body');
        $this->postJson('/api/admin/legal/other', ['body' => $body, 'ask_again' => true])->assertNotFound();
        [$user, $tenant] = $this->workspace();
        auth('admin')->logout();
        $this->as($user, $tenant)->getJson('/api/admin/legal')->assertUnauthorized();
    }

    public function test_the_start_page_shows_only_plans_on_sale(): void
    {
        DB::table('plans')->where('slug', 'pro')->update(['active' => false]);
        $site = $this->getJson('/api/site')->assertOk();
        $this->assertNotContains('Pro', array_column($site->json('plans'), 'name'));
        $this->assertContains('WooCommerce', $site->json('works_with'));
        $this->assertNotContains('Etsy', $site->json('works_with'));
        Settings::save('site', ['growvia.site.enabled' => false]);
        $this->getJson('/api/site')->assertNotFound();
        Settings::save('site', ['growvia.site.enabled' => true]);
    }

    private function failed(object $job, string $queue = 'default'): int
    {
        config(['queue.default' => 'database']);
        $job instanceof \Closure ? $job() : dispatch($job);
        $row = DB::table('jobs')->latest('id')->first();
        DB::table('jobs')->delete();

        return DB::table('failed_jobs')->insertGetId(['uuid' => json_decode($row->payload)->uuid, 'connection' => 'database', 'queue' => $queue, 'payload' => $row->payload, 'exception' => "RuntimeException: jo@shop.example was refused\n#0 secret trace", 'failed_at' => now()]);
    }

    public function test_only_safe_jobs_can_run_again(): void
    {
        [$user, $tenant] = $this->workspace();
        $send = $this->failed(new SendContacts(1, $tenant->id, 'list', 'News'));
        $news = $this->failed(new MailAnnouncement(1));
        $reset = $this->failed(fn () => $user->notify(new ResetPassword('token')), 'high');
        $mail = $this->failed(fn () => $user->notify(new TaskAssigned('Shop', 'Boss', 'Call the buyer', null)));

        $rows = collect($this->admin()->getJson('/api/admin/failed-jobs')->assertOk()->assertDontSee('jo@shop.example')->assertDontSee('secret trace')->json('data'))->keyBy('id');
        $this->assertSame([true, false, false, true], array_map(fn ($id) => $rows[$id]['again'], [$send, $news, $reset, $mail]));
        $this->assertSame($tenant->name, $rows[$send]['workspace']);
        $this->postJson("/api/admin/failed-jobs/again/{$news}")->assertUnprocessable();
        $this->postJson("/api/admin/failed-jobs/again/{$send}")->assertOk()->assertJsonPath('again', 1);
        $this->assertSame(1, DB::table('jobs')->count());
        $this->postJson('/api/admin/failed-jobs/again')->assertOk()->assertJsonPath('again', 1);
        $this->assertSame([$news, $reset], DB::table('failed_jobs')->orderBy('id')->pluck('id')->all());

        DB::table('failed_jobs')->where('id', $news)->update(['payload' => 'broken']);
        $this->getJson('/api/admin/failed-jobs')->assertOk();
        $this->deleteJson("/api/admin/failed-jobs/{$news}")->assertNoContent();
        $this->deleteJson('/api/admin/failed-jobs')->assertNoContent();
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_late_e_mail_is_not_sent_any_more(): void
    {
        [$user, $tenant] = $this->workspace();
        $id = $this->failed(fn () => $user->notify(new TaskAssigned('Shop', 'Boss', 'Call the buyer', null)));
        DB::table('failed_jobs')->where('id', $id)->update(['failed_at' => now()->subDays(4)]);
        $this->admin()->postJson("/api/admin/failed-jobs/again/{$id}")->assertUnprocessable();
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }
}

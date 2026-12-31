<?php

namespace Tests\Feature;

use App\Leads\Leads;
use App\Models\Admin;
use App\Models\AiUsage;
use App\Models\AppError;
use App\Models\Lead;
use App\Platform\ErrorLog;
use App\Support\UserError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

/** What came out of writing to companies, and the errors a super admin sees. */
class ResultsTest extends TestCase
{
    use RefreshDatabase;

    public function test_buyer_results_are_counted_from_the_history(): void
    {
        [$user, $tenant] = $this->workspace();
        $url = '/api/leads/results?days=30';
        $this->as($user, $tenant)->getJson($url)->assertOk()->assertJsonPath('contacted', 0)->assertJsonPath('days_to_answer', null)->assertJsonPath('by.country', []);

        $this->inTenant($tenant, function () {
            $leads = app(Leads::class);
            $add = fn (string $name, string $country, string $type = 'manual') => $leads->add(['company' => $name, 'country' => $country, 'business_type' => 'Shop'], "https://{$name}.example", $type);
            $this->travelTo(now()->subDays(60));
            $leads->move($add('old', 'France'), 'contacted'); // Before the period.
            $this->travelBack();
            $this->travelTo(now()->subDays(20));
            [$a, $b, $c, $d, $slip] = [$add('a', 'France'), $add('b', 'france', 'directory'), $add('c', 'Spain'), $add('d', 'Spain'), $add('slip', 'Spain')];
            $add('never', 'Italy');
            foreach ([$a, $b, $c, $d, $slip] as $lead) {
                $leads->move($lead, 'contacted');
            }
            $a->sources()->create(['type' => 'website', 'source_url' => 'https://a.example/x', 'collected_at' => now()]);
            $this->travel(2)->days();
            $leads->move($a, 'replied');
            $leads->move($slip, 'replied');
            $leads->move($slip, 'contacted');
            $this->travel(2)->days();
            $leads->move($a, 'won');
            $leads->move($b, 'replied');
            $leads->move($c, 'lost');
            $this->travelBack();
            $d->tasks()->where('type', 'follow_up')->firstOrFail()->update(['status' => 'done']);
            Lead::where('company', 'a')->update(['fit_score' => 90]);
            AiUsage::create(['task' => 'outreach', 'status' => 'succeeded', 'credits' => 4]);
            AiUsage::create(['task' => 'listing', 'status' => 'succeeded', 'credits' => 9]);
        });
        $r = $this->as($user, $tenant)->getJson($url)->assertOk()->json();
        $this->assertSame([5, 2, 1, 1], [$r['contacted'], $r['answered'], $r['won'], $r['lost']]);
        $this->assertEquals(3, $r['days_to_answer']); // Between 2 and 4 days.
        $this->assertSame(['added' => 6, 'good' => 1], $r['new']);
        $this->assertSame(4, $r['credits']);
        $this->assertSame(1, $r['follow_ups']['done']);
        $this->assertSame(['name' => 'Spain', 'contacted' => 3, 'answered' => 0, 'won' => 0], $r['by']['country'][0]);
        $this->assertSame([2, 2, 1], array_slice(array_values($r['by']['country'][1]), 1));
        $this->assertSame(['manual' => 4, 'directory' => 1], array_column($r['by']['source'], 'contacted', 'name'));
        $this->as($user, $tenant)->getJson('/api/leads/results?days=365')->assertJsonPath('contacted', 6);

        [$other, $theirs] = $this->workspace('Other');
        $this->as($other, $theirs)->getJson($url)->assertJsonPath('contacted', 0)->assertJsonPath('new.added', 0);
    }

    public function test_the_same_error_is_one_row_and_opens_again(): void
    {
        $admin = Admin::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'secret-123']);
        Route::get('/api/break/{id}', fn () => throw new RuntimeException('No access for jo@shop.example with key abc123def456ghi789jkl012mno'));
        Route::get('/api/refuse', fn () => throw new UserError('Just a hint'));
        $this->getJson('/api/break/1')->assertServerError();
        $this->getJson('/api/break/2')->assertServerError();
        $this->getJson('/api/refuse')->assertUnprocessable();

        $this->getJson('/api/admin/errors')->assertUnauthorized();
        $this->actingAs($admin, 'admin');
        $row = $this->getJson('/api/admin/errors')->assertOk()->assertJsonPath('open', 1)->assertJsonCount(1, 'page.data')->json('page.data.0');
        $this->assertSame([2, 'web', 'GET /api/break/{id}', 'No access for (e-mail) with key (hidden)'], [$row['times'], $row['kind'], $row['page'], $row['message']]);
        $this->assertStringStartsWith('tests/Feature/ResultsTest.php:', $row['place']);
        $this->getJson('/api/admin/overview')->assertJsonPath('system.errors', 1);

        $this->postJson("/api/admin/errors/solve/{$row['id']}")->assertNoContent();
        $this->getJson('/api/admin/errors')->assertJsonPath('open', 0);
        $this->getJson('/api/admin/errors?show=solved')->assertJsonCount(1, 'page.data');
        $this->getJson('/api/break/3');
        $this->getJson('/api/admin/errors')->assertJsonPath('open', 1)->assertJsonPath('page.data.0.times', 3);
        $this->postJson('/api/admin/errors/solve')->assertNoContent();
        $this->assertSame(0, AppError::whereNull('solved_at')->count());

        $this->travel(91)->days();
        $this->artisan('growvia:clean')->assertSuccessful();
        $this->assertSame(0, AppError::count());
    }

    public function test_values_from_the_database_are_not_shown(): void
    {
        try {
            DB::transaction(fn () => DB::table('users')->insert(['email' => null, 'name' => 'Private Person', 'password' => 'top-secret']));
        } catch (\Throwable $e) {
            ErrorLog::record($e);
        }
        $row = AppError::sole();
        $this->assertStringNotContainsString('Private Person', $row->message.$row->trace);
        $this->assertStringNotContainsString('top-secret', $row->message.$row->trace);
        $this->assertSame("Duplicate entry (hidden) for key 'users_email_unique'", ErrorLog::clean("Duplicate entry 'O'Neil Smith' for key 'users_email_unique'"));
        $this->assertSame('ERROR: duplicate key value violates unique constraint "u"', ErrorLog::clean("ERROR: duplicate key value violates unique constraint \"u\"\nDETAIL:  Key (name)=(Jo) already exists."));
        $this->assertSame('GET https://api.example/v1 failed', ErrorLog::clean('GET https://api.example/v1?token=abc failed'));
    }

    public function test_a_page_that_crashed_in_the_browser_is_listed(): void
    {
        $this->postJson('/api/browser-errors', ['message' => 'x', 'page' => '/'])->assertUnauthorized();
        [$user, $tenant] = $this->workspace();
        foreach ([12, 13] as $id) {
            $this->as($user, $tenant)->postJson('/api/browser-errors', ['message' => 'x is undefined', 'page' => "/leads/{$id}?a=jo"])->assertNoContent();
        }
        $this->assertSame(['browser', '/leads/{id}', 2], array_values(AppError::sole()->only(['kind', 'page', 'times'])));
        $this->as($user, $tenant)->getJson('/api/admin/errors')->assertUnauthorized();
    }
}

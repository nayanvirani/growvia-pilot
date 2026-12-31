<?php

namespace Tests\Feature;

use App\Billing\Billing;
use App\Models\Payment;
use App\Models\SupportRequest;
use App\Models\User;
use App\Notifications\BillingNotice;
use App\Notifications\TextCommented;
use App\Notifications\WorkspaceInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PlanEndTest extends TestCase
{
    use RefreshDatabase;

    private function mails(User $owner): array
    {
        return Notification::sent($owner, BillingNotice::class)->map(fn ($n) => html_entity_decode(strip_tags((string) $n->toMail($owner)->render()), ENT_QUOTES))->all();
    }

    public function test_a_trial_that_ends_names_the_dates_the_price_and_how_to_pay(): void
    {
        Notification::fake();
        $this->travelTo('2027-01-01 06:00:00');
        config(['growvia.billing.instructions' => "UPI: shop@bank\nAccount [main] 123"]);
        [$owner, $tenant] = $this->workspace();
        $plan = fn () => $this->as($owner, $tenant)->getJson('/api/notices')->json('plan');
        $this->assertFalse($plan()['ending']);

        foreach (range(1, 23) as $day) {
            $this->travelTo('2027-01-01 06:00:00');
            $this->travel($day)->days();
            $this->artisan('growvia:tick');
            $this->artisan('growvia:tick');
        }
        $mails = $this->mails($owner);
        $this->assertCount(4, $mails);
        $this->assertStringContainsString('Your trial ends on 15 Jan 2027.', $mails[0]);
        $this->assertStringContainsString('Plans start at INR 999 a month.', $mails[0]);
        $this->assertStringContainsString('UPI: shop@bank', $mails[0]);
        $this->assertStringContainsString('Account [main] 123', $mails[0]);
        $this->assertStringContainsString('Your trial ended on 15 Jan 2027. Everything keeps working until 22 Jan 2027.', $mails[1]);
        $this->assertStringContainsString('becomes read-only on 22 Jan 2027', $mails[2]);
        $this->assertStringContainsString('read-only until it is renewed', $mails[3]);
        $this->assertSame('expired', $plan()['status']);
        $this->assertTrue($plan()['trial']);
    }

    public function test_somebody_who_has_paid_is_not_asked_to_pay_again(): void
    {
        Notification::fake();
        config(['growvia.billing.instructions' => 'UPI: shop@bank']);
        [$owner, $tenant] = $this->workspace();
        $this->travel(10)->days();
        $this->inTenant($tenant, fn () => SupportRequest::create(['kind' => 'payment', 'user_id' => $owner->id, 'plan_id' => $tenant->plan_id]));
        $this->artisan('growvia:tick');
        $mail = $this->mails($owner)[0];
        $this->assertStringContainsString('We are checking it', $mail);
        $this->assertStringNotContainsString('shop@bank', $mail);
        $this->as($owner, $tenant)->getJson('/api/notices')->assertJsonPath('plan.claimed', true);

        // Once the next cycle is recorded, the warning is gone although the trial still runs.
        app(Billing::class)->change($tenant, fn () => Payment::create(['plan_id' => $tenant->plan_id, 'amount' => 2999, 'currency' => 'INR', 'method' => 'upi', 'paid_on' => now(), 'cycle_start' => now()->addDays(4), 'cycle_end' => now()->addDays(34)]));
        $this->as($owner, $tenant)->getJson('/api/notices')->assertJsonPath('plan.status', 'trialing')->assertJsonPath('plan.ending', false);

        // Weeks later the reminder repeats what was paid.
        $this->travel(29)->days();
        $this->artisan('growvia:tick');
        $this->assertStringContainsString('Your last payment was INR 2,999 for the', collect($this->mails($owner))->last());
    }

    public function test_typed_names_and_comments_cannot_put_links_into_e_mails(): void
    {
        $link = '[Click here](https://evil.example/x) ![p](https://evil.example/y.png) <a href="https://evil.example/z">z</a>';
        $to = new User(['email' => 'a@example.com']);
        $invitation = (new WorkspaceInvitation($link, 'member', 'https://good.example/i'));
        $branded = clone $invitation;
        $branded->brand = ['name' => $link, 'logo_url' => null, 'support_email' => null];
        foreach ([$invitation, $branded, new TextCommented($link, $link, $link, $link, 1)] as $mail) {
            $html = (string) $mail->toMail($to)->render();
            $page = new \DOMDocument;
            @$page->loadHTML($html);
            foreach (['a' => 'href', 'img' => 'src'] as $tag => $attribute) {
                foreach ($page->getElementsByTagName($tag) as $node) {
                    $this->assertStringNotContainsString('evil.example', $node->getAttribute($attribute), $mail::class);
                }
            }
            $this->assertStringContainsString('Click here', $html);
        }
        $this->assertStringContainsString('href="https://good.example/i"', (string) $invitation->toMail($to)->render());
    }
}

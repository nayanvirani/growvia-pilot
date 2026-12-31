<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Platform\Backup;
use App\Platform\LiveCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Browser protection and the checks before going live. */
class LiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_answer_carries_the_browser_protection(): void
    {
        foreach (['/login', '/admin/login', '/api/me'] as $path) {
            $this->get($path)->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeaderMissing('Strict-Transport-Security');
        }
        $policy = $this->get('/login')->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("frame-ancestors 'none'", $policy);
        $this->assertStringNotContainsString('unsafe', $policy);

        $this->app['env'] = 'production';
        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security');
        $this->get('http://localhost/login')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_live_checks_find_what_is_wrong_and_need_a_super_admin(): void
    {
        $this->getJson('/api/admin/server')->assertUnauthorized();
        $admin = Admin::create(['name' => 'A', 'email' => 'admin@growvia-pilot.test', 'password' => 'admin12345']);
        config(['app.debug' => true, 'app.url' => 'http://shop.example', 'session.secure' => false, 'queue.default' => 'database']);
        $good = fn () => collect($this->actingAs($admin->fresh(), 'admin')->getJson('/api/admin/server')->assertOk()->json('checks'))->pluck('ok', 'title');

        $before = $good();
        foreach (['Live mode', 'Error details are hidden', 'HTTPS address', 'Sign-in cookies need HTTPS', 'Background jobs', 'No sample accounts'] as $title) {
            $this->assertFalse($before[$title], $title);
        }

        $admin->update(['email' => 'owner@shop.example']);
        config(['app.debug' => false, 'app.url' => 'https://shop.example', 'session.secure' => true]);
        $this->app['env'] = 'production';
        Cache::put('worker:main', now()->getTimestamp());
        Cache::put('worker:agent', now()->getTimestamp());
        $after = $good();
        foreach (['Live mode', 'Error details are hidden', 'HTTPS address', 'Sign-in cookies need HTTPS', 'Background jobs', 'No sample accounts'] as $title) {
            $this->assertTrue($after[$title], $title);
        }
    }

    public function test_an_old_or_failed_backup_is_not_good(): void
    {
        $this->app->useStoragePath($folder = sys_get_temp_dir().'/live-'.uniqid());
        try {
            File::ensureDirectoryExists(Backup::folder());
            $state = function (array $status): bool {
                File::put(Backup::folder().'/status.json', json_encode($status));

                return collect(app(LiveCheck::class)->results())->firstWhere('title', 'Backup of the last day')['ok'];
            };
            $this->assertTrue($state(['at' => now()->subHours(5)->toIso8601String()]));
            $this->assertFalse($state(['at' => now()->subDays(3)->toIso8601String()]));
            $this->assertFalse($state(['at' => now()->toIso8601String(), 'check_error' => 'x']));
            $this->assertFalse($state([]));
        } finally {
            File::deleteDirectory($folder);
        }
    }
}

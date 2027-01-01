<?php

namespace App\Http\Controllers;

use App\Campaigns\SplitTests;
use App\Models\Product;
use App\Models\SplitTest;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** The public side of split tests: the script for the shop, and what it reports. Nothing here needs or gives a login. */
class SplitScriptController extends Controller
{
    public function __construct(private TenantContext $context) {}

    public function script(string $key, Request $request)
    {
        $tenant = $this->tenant($key);
        $this->noteShop($tenant, (string) parse_url((string) $request->header('Referer'), PHP_URL_HOST));
        $tests = Cache::remember("split-script:{$key}", 60, fn () => $this->context->run($tenant, fn () => SplitTests::running($tenant)));
        $data = json_encode(['base' => url("/t/{$key}"), 'tests' => $tests], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
        // U+2028 and U+2029 end a line in older browsers.
        $data = str_replace(["\u{2028}", "\u{2029}"], ['\u2028', '\u2029'], $data);

        return response(str_replace('__DATA__', $data, file_get_contents(resource_path('shop/test.js'))), 200, ['Content-Type' => 'application/javascript; charset=UTF-8', 'Cache-Control' => 'public, max-age=60']);
    }

    /** The body is plain text, because browsers only send that to another site without asking first. */
    public function seen(string $key, Request $request, SplitTests $tests)
    {
        $tenant = $this->tenant($key);
        $sent = strlen($request->getContent()) <= 2000 ? json_decode($request->getContent(), true) : null;
        $visitor = $sent['v'] ?? null;
        if (is_array($sent) && is_string($visitor) && preg_match('/^[0-9a-f]{32}$/D', $visitor)) {
            $ids = fn ($v) => array_slice(array_filter(is_array($v) ? $v : [], is_int(...)), 0, 20);
            $order = is_string($sent['o'] ?? null) && preg_match('/^\d{1,20}$/D', $sent['o']) ? $sent['o'] : null;
            $this->context->run($tenant, fn () => $tests->seen($visitor, $ids($sent['s'] ?? null), $ids($sent['m'] ?? null), $order));
        }

        return response()->noContent();
    }

    public function preview(string $key, string $token)
    {
        $tenant = $this->tenant($key);

        return $this->context->run($tenant, function () use ($token) {
            $test = SplitTest::find((int) $token);
            abort_unless($test && hash_equals(SplitTests::preview($test), $token), 404);

            return response()->json($test->only(['what', 'old', 'new']), 200, ['Access-Control-Allow-Origin' => '*']);
        });
    }

    private function tenant(string $key): Tenant
    {
        return Tenant::where('script_key', $key)->firstOrFail();
    }

    /** The script was loaded by a page of this shop, so it is installed. */
    private function noteShop(Tenant $tenant, string $host): void
    {
        if ($host === '' || ($tenant->script_seen_at?->gt(now()->subHour()) ?? false) || ! Cache::add("split-shop:{$tenant->id}:".md5($host), 1, 60)) {
            return;
        }
        $ours = $this->context->run($tenant, fn () => Product::whereNotNull('url')->where(fn ($q) => $q->whereLike('url', 'https://'.addcslashes($host, '%_\\').'/%')->orWhereLike('url', 'http://'.addcslashes($host, '%_\\').'/%'))->exists());
        if ($ours) {
            Tenant::whereKey($tenant->id)->update(['script_seen_at' => now()]);
        }
    }
}

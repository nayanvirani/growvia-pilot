<?php

namespace App\Campaigns;

use App\Approvals\Approvals;
use App\Models\ContentItem;
use App\Models\Experiment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SplitTest;
use App\Models\SplitVisitor;
use App\Models\Task;
use App\Models\Tenant;
use App\Platform\Features;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Half of the visitors see the old product page, half the new one. Their orders decide. */
class SplitTests
{
    /** Shops whose pages take a script and whose orders can be matched with a visitor. */
    public const PLATFORMS = ['shopify', 'woocommerce'];

    public const LONGEST = 90;

    /** Shorter than two weeks, one weekend or one pay day could decide. */
    public const SHORTEST = 14;

    private const MOST_VISITORS = 200000;

    public function __construct(private TenantContext $context, private Approvals $approvals) {}

    public static function hash(string $visitor): string
    {
        return substr(hash('sha256', $visitor), 0, 32);
    }

    /** The script works it out in the same way, so nobody can choose a side. */
    public static function seesNew(string $visitor, int $test): bool
    {
        return hexdec(substr($visitor, ($test % 16) * 2, 2)) % 2 === 1;
    }

    public function key(): string
    {
        $tenant = $this->context->tenant();
        if (! $tenant->script_key) {
            Tenant::whereKey($tenant->id)->whereNull('script_key')->update(['script_key' => Str::random(24)]);
            $tenant->refresh();
        }

        return $tenant->script_key;
    }

    public static function preview(SplitTest $test): string
    {
        return $test->id.'-'.substr(hash_hmac('sha256', "split-test:{$test->id}", (string) config('app.key')), 0, 32);
    }

    /** What the script needs in the shop. Nothing runs while everything is stopped. */
    public static function running(Tenant $tenant): array
    {
        if ($tenant->status !== 'active' || $tenant->stopped_at || config('growvia.stopped') || ! Features::on('splits', $tenant)) {
            return [];
        }

        return SplitTest::with('product:id,url')->where('status', 'running')->get()->map(fn ($t) => ['id' => $t->id, 'path' => self::path($t->product)] + $t->only(['what', 'old', 'new']))->filter(fn ($t) => $t['path'] !== '')->values()->all();
    }

    private static function path(Product $p): string
    {
        return rtrim(rawurldecode((string) parse_url((string) $p->url, PHP_URL_PATH)), '/');
    }

    public function create(Product $product, string $what, string $new): SplitTest
    {
        $this->assertPossible($product);
        $new = trim(preg_replace('/\s+/u', ' ', $new));
        if ($what === 'title' && $new === $product->title) {
            throw new UserError('Write a title that is different from the one now.');
        }

        return SplitTest::create(['product_id' => $product->id, 'what' => $what, 'old' => mb_substr($product->title, 0, 255), 'new' => $new])->refresh();
    }

    public function start(SplitTest $test): void
    {
        $product = $test->product;
        $this->assertPossible($product);
        if (! $this->context->tenant()->script_seen_at) {
            throw new UserError('Add the small script to your shop first. This page shows how.');
        }
        DB::transaction(function () use ($test, $product) {
            Product::whereKey($product->id)->lockForUpdate()->first();
            if (SplitTest::where('product_id', $product->id)->where('status', 'running')->exists()) {
                throw new UserError('Another test is running for this product. End that one first, or nobody knows what helped.');
            }
            // The title may have changed since the draft was written. The script looks for the one of today.
            if (! SplitTest::whereKey($test->id)->where('status', 'draft')->update(['status' => 'running', 'old' => mb_substr($product->title, 0, 255), 'needed' => self::needed($product), 'started_at' => now()])) {
                throw new UserError('This test was already started.');
            }
        });
        Audit::log('split_test.started', $test->new);
        $this->fresh();
    }

    /** @param 'old'|'new'|null $keep null when nobody has decided yet */
    public function end(SplitTest $test, ?string $keep, string $by = 'person'): void
    {
        if ($test->status === 'draft' || ($test->status === 'done' && ($test->kept || ! $keep))) {
            throw new UserError('This test has already ended.');
        }
        DB::transaction(function () use ($test, $keep, $by) {
            if ($test->status === 'running') {
                $test->fill(['status' => 'done', 'ended_at' => now(), 'ended_by' => $by]);
                $test->result = $this->figures($test);
            }
            $test->fill(['kept' => $keep])->save();
            if ($keep === null) {
                return;
            }
            $this->learn($test);
            if ($keep === 'new') {
                $this->keep($test);
            }
        });
        Audit::log('split_test.ended', $test->new);
        $this->fresh();
    }

    public function remove(SplitTest $test): void
    {
        if ($test->status === 'running') {
            throw new UserError('End this test first.');
        }
        $test->delete();
    }

    /** The result for the AI, in the same place as all other tests. */
    private function learn(SplitTest $test): void
    {
        $r = $test->result;
        Experiment::create([
            'idea' => mb_substr(($test->what === 'title' ? 'New product title: ' : 'A line below the title: ')."“{$test->new}”", 0, 250), 'how' => mb_substr("Half of the visitors of “{$test->old}” saw it.", 0, 1000), 'watch' => 'Orders per visitor',
            'status' => 'done', 'finished_at' => now(), 'result' => ['better' => 'better', 'worse' => 'worse'][$r['verdict']] ?? 'same',
            'learned' => "Old page: {$r['old']['buyers']} of {$r['old']['visitors']} visitors bought. New page: {$r['new']['buyers']} of {$r['new']['visitors']}.".(in_array($r['verdict'], ['better', 'worse'], true) ? '' : ' The difference can be chance.'),
        ]);
    }

    private function keep(SplitTest $test): void
    {
        if ($test->what !== 'title') {
            Task::create(['type' => 'test', 'title' => mb_substr("Add this line to your product page: {$test->old}", 0, 250), 'details' => $test->new, 'link' => "/campaigns/page-tests/{$test->id}", 'due_on' => now()->addDays(2)]);

            return;
        }
        // Only the title goes to the shop. An empty text is never sent, so the description stays.
        $item = ContentItem::create(['product_id' => $test->product_id, 'type' => 'listing', 'title' => $test->new, 'body' => '', 'meta' => ['split_test' => $test->id]])->refresh();
        $approval = $this->approvals->request($item, Audit::userId(), 'It was tested with half of the visitors.');
        $this->approvals->decide($approval, true, 'Kept after a test');
    }

    private function assertPossible(Product $p): void
    {
        if (! in_array($p->store->platform, self::PLATFORMS, true) || ! $p->store->live()) {
            throw new UserError('A test like this works with a connected Shopify or WooCommerce shop.');
        }
        if (self::path($p) === '') {
            throw new UserError('The shop gave no public address for this product.');
        }
    }

    private function fresh(): void
    {
        Cache::forget('split-script:'.$this->key());
    }

    /** Visitors needed to notice that half as many more, or fewer, buy. The rate so far decides, 2 of 100 when it is not known. */
    private static function needed(Product $p): int
    {
        $orders = ($p->page_views ?? 0) >= 200 ? OrderItem::sold()->where('orders.store_id', $p->store_id)->where('product_ref', $p->external_id)->where('placed_at', '>=', now()->subDays(30))->distinct()->count('orders.id') : null;
        $rate = min(0.15, max(0.005, $orders ? $orders / $p->page_views : 0.02));

        return max(400, (int) (ceil(128 * (1 - $rate) / $rate / 100) * 100));
    }

    /** Visitors, buyers and sales of both sides, and what can be said about them. */
    public function figures(SplitTest $test): array
    {
        $side = ['visitors' => 0, 'orders' => 0, 'buyers' => 0, 'sales' => 0.0, 'returned' => 0];
        $sides = [0 => $side, 1 => $side];
        foreach (SplitVisitor::where('split_test_id', $test->id)->groupBy('new_page')->selectRaw('new_page, COUNT(*) as n')->toBase()->get() as $r) {
            $sides[(int) $r->new_page]['visitors'] = (int) $r->n;
        }
        $seen = $buyers = [];
        foreach ($this->orders($test) as $o) {
            $at = (int) $o->new_page;
            if (isset($seen[$o->id])) {
                continue;
            }
            $seen[$o->id] = true;
            $back = in_array($o->status, ['refunded', 'fully refunded'], true);
            $sides[$at]['returned'] += $back ? 1 : 0;
            if (in_array($o->status, Order::LOST, true)) {
                continue;
            }
            $sides[$at]['orders']++;
            $sides[$at]['sales'] += (float) $o->total;
            $sides[$at]['buyers'] += isset($buyers[$o->visitor]) ? 0 : 1;
            $buyers[$o->visitor] = true;
        }

        return ['old' => $sides[0], 'new' => $sides[1], 'currency' => $test->product?->currency] + self::judge($sides[0], $sides[1], (int) $test->needed, $test->started_at && $test->started_at->diffInDays($test->ended_at ?? now()) >= self::SHORTEST);
    }

    /** Orders with this product by people who took part, placed after they saw the page. */
    private function orders(SplitTest $test): array
    {
        $p = $test->product;
        $query = fn (string $ours, string $theirs) => SplitVisitor::query()->where('split_test_id', $test->id)
            ->join('orders', fn ($j) => $j->on("orders.{$theirs}", '=', "split_visitors.{$ours}")->on('orders.tenant_id', '=', 'split_visitors.tenant_id'))
            ->where('orders.store_id', $p->store_id)->whereColumn('orders.placed_at', '>=', 'split_visitors.created_at')->when($test->ended_at, fn ($q, $end) => $q->where('orders.placed_at', '<=', $end))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('order_items')->whereColumn('order_items.order_id', 'orders.id')->where('order_items.product_ref', $p->external_id))
            ->orderBy('split_visitors.id')->limit(20000)->toBase()->get(['orders.id', 'orders.total', 'orders.status', 'split_visitors.visitor', 'split_visitors.new_page'])->all();

        return [...$query('visitor', 'visit'), ...$query('order_ref', 'external_id')];
    }

    /**
     * The plain comparison of two shares. It is only called better or worse once as many people took part as were
     * planned at the start: whoever looks every day and stops at the first good moment would fool themselves.
     */
    public static function judge(array $a, array $b, int $needed, bool $long = true): array
    {
        $all = $a['visitors'] + $b['visitors'];
        $done = $long && $needed > 0 && $all >= $needed;
        if (! $a['visitors'] || ! $b['visitors']) {
            return ['verdict' => $done ? 'same' : 'early', 'z' => null, 'chance' => null, 'from' => null, 'to' => null];
        }
        // One more buyer and one more visitor on each side keep small numbers from looking certain.
        $share = fn ($s) => [min($s['buyers'], $s['visitors']) + 1, $s['visitors'] + 2];
        [[$x, $n], [$y, $m]] = [$share($a), $share($b)];
        $difference = $y / $m - $x / $n;
        $error = sqrt(($x / $n) * (1 - $x / $n) / $n + ($y / $m) * (1 - $y / $m) / $m);
        $z = $difference / $error;

        return [
            'verdict' => ! $done ? 'early' : ($z >= 1.96 ? 'better' : ($z <= -1.96 ? 'worse' : 'same')), 'z' => round($z, 3), 'chance' => round(100 * self::below($z), 1),
            'from' => round(100 * ($difference - 1.96 * $error), 2), 'to' => round(100 * ($difference + 1.96 * $error), 2),
        ];
    }

    /** The share of a normal curve below z (Abramowitz and Stegun 26.2.17). */
    private static function below(float $z): float
    {
        $t = 1 / (1 + 0.2316419 * abs($z));
        $tail = exp(-$z * $z / 2) / sqrt(2 * M_PI) * $t * (0.319381530 + $t * (-0.356563782 + $t * (1.781477937 + $t * (-1.821255978 + $t * 1.330274429))));

        return $z >= 0 ? 1 - $tail : $tail;
    }

    /** Once an hour: protects sales, and tells when enough people took part. */
    public function watch(): void
    {
        foreach (SplitTest::with('product')->where('status', 'running')->get() as $test) {
            $f = $this->figures($test);
            $link = "/campaigns/page-tests/{$test->id}";
            if ($f['z'] !== null && $f['z'] <= -3 && $f['old']['buyers'] + $f['new']['buyers'] >= 20) {
                $this->end($test, 'old', 'worse');
                Audit::alert("The new page for “{$test->old}” sold clearly less, so the test was ended. Everybody sees the old page.", 'error', $link);
            } elseif ($f['verdict'] !== 'early' && ! $test->told_at) {
                $test->update(['told_at' => now()]);
                Audit::alert("Your page test for “{$test->old}” has a result.", 'info', $link);
            } elseif ($test->started_at->lte(now()->subDays(self::LONGEST))) {
                $this->end($test, null, 'time');
                Audit::alert("The page test for “{$test->old}” ended after ".self::LONGEST.' days. Decide which page you want to keep.', 'info', $link);
            }
        }
    }

    /** What the script reported from the shop. */
    public function seen(string $visitor, array $seen, array $missed, ?string $order): void
    {
        $hash = self::hash($visitor);
        if ($order !== null) {
            SplitVisitor::where('visitor', $hash)->whereNull('order_ref')->update(['order_ref' => $order]);

            return;
        }
        $running = array_column(self::running($this->context->tenant()), 'id');
        foreach (array_intersect($running, $seen) as $id) {
            if (Cache::remember("split-count:{$id}", 600, fn () => SplitVisitor::where('split_test_id', $id)->count()) < self::MOST_VISITORS) {
                SplitVisitor::query()->toBase()->insertOrIgnore(['tenant_id' => $this->context->id(), 'split_test_id' => $id, 'visitor' => $hash, 'new_page' => self::seesNew($visitor, $id), 'created_at' => now()]);
            }
        }
        if ($missed = array_intersect($running, $missed)) {
            SplitTest::whereIn('id', $missed)->whereNull('missed_at')->update(['missed_at' => now()]);
        }
    }
}

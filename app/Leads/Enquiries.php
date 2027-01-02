<?php

namespace App\Leads;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Ai\Writer;
use App\Catalog\Matches;
use App\Models\Enquiry;
use App\Models\Icp;
use App\Models\Lead;
use App\Models\Product;
use App\Stores\Stores;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Enquiries from IndiaMART, the contact form and by hand in one list. The order is plain counting, no AI. */
class Enquiries
{
    public const LARGE = 100;

    public const GOOD = 50;

    /** Words that say nothing about what somebody wants to buy. */
    private const EMPTY = ['with', 'from', 'this', 'that', 'need', 'want', 'your', 'please', 'send', 'price', 'product', 'products', 'quality', 'best', 'piece', 'pieces', 'size', 'color', 'colour', 'looking', 'require', 'required', 'interested'];

    /** Countries that often ask, by the code IndiaMART uses. Others keep their code. */
    private const LANDS = ['IN' => 'India', 'US' => 'United States', 'GB' => 'United Kingdom', 'AE' => 'United Arab Emirates', 'SA' => 'Saudi Arabia', 'QA' => 'Qatar', 'OM' => 'Oman', 'KW' => 'Kuwait', 'BH' => 'Bahrain', 'DE' => 'Germany', 'FR' => 'France', 'IT' => 'Italy', 'ES' => 'Spain', 'NL' => 'Netherlands', 'AU' => 'Australia', 'NZ' => 'New Zealand', 'CA' => 'Canada', 'SG' => 'Singapore', 'MY' => 'Malaysia', 'NP' => 'Nepal', 'BD' => 'Bangladesh', 'LK' => 'Sri Lanka', 'ZA' => 'South Africa', 'KE' => 'Kenya', 'NG' => 'Nigeria', 'JP' => 'Japan'];

    public function __construct(private TenantContext $context, private Leads $leads, private AiRouter $ai, private Prompts $prompts) {}

    /**
     * @param  list<array{external_id: string, text: string, received_at: mixed, kind?: ?string, company?: ?string, name?: ?string, email?: ?string, phone?: ?string, city?: ?string, country?: ?string, product?: ?string}>  $rows
     * @return int How many are new
     */
    public function save(string $source, array $rows, bool $tell = true): int
    {
        $known = Enquiry::where('source', $source)->whereIn('external_id', array_column($rows, 'external_id'))->pluck('external_id')->flip();
        $words = $this->sold();
        $new = 0;
        foreach ($rows as $r) {
            if (isset($known[$r['external_id']])) {
                continue;
            }
            $cut = fn (?string $v, int $n) => ($v = trim(mb_scrub((string) $v))) === '' ? null : mb_substr($v, 0, $n);
            $r = ['company' => $cut($r['company'] ?? null, 190), 'name' => $cut($r['name'] ?? null, 120), 'email' => $cut($r['email'] ?? null, 190), 'phone' => $cut($r['phone'] ?? null, 40), 'city' => $cut($r['city'] ?? null, 120),
                'country' => $cut(self::LANDS[strtoupper($r['country'] ?? '')] ?? $r['country'] ?? null, 80), 'product' => $cut($r['product'] ?? null, 250), 'text' => $cut(Stores::plain($r['text']), 5000) ?? '', 'kind' => $r['kind'] ?? null, 'external_id' => $r['external_id'], 'received_at' => $r['received_at']];
            [$score, $reasons] = $this->score($r, $words);
            $new += (int) Enquiry::firstOrCreate(['source' => $source, 'external_id' => $r['external_id']], $r + ['score' => $score, 'reasons' => $reasons])->wasRecentlyCreated;
        }
        if ($new && $tell) {
            Audit::alert($new === 1 ? 'A new enquiry came in.' : "{$new} new enquiries came in.", 'info', '/leads/enquiries');
        }

        return $new;
    }

    /** What this shop sells, as single words. */
    private function sold(): array
    {
        $tenant = $this->context->tenant();
        $texts = [...Product::where('status', 'active')->latest('id')->limit(3000)->pluck('title')->all(), ...(array) ($tenant->profile['products'] ?? [])];

        return array_flip($this->words(implode(' ', array_filter($texts, is_string(...)))));
    }

    /** @return list<string> Long words in small letters and without a plural s */
    private function words(string $text): array
    {
        $all = array_map(fn ($w) => mb_strlen($w) > 4 ? rtrim($w, 's') : $w, preg_split('/[^\p{L}\p{M}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY));

        return array_values(array_unique(array_filter($all, fn ($w) => mb_strlen($w) > 3 && ! in_array($w, self::EMPTY, true))));
    }

    /** The largest number of pieces in a text. Sizes, prices, years and phone numbers do not count. */
    public static function pieces(string $text): int
    {
        $text = preg_replace('/\+?\d[\d\s().-]{7,}\d/', ' ', $text); // Phone numbers and dates.
        preg_match_all('/(?<![\d.,\/+-])(?<!₹)(?<!₹ )(?<!rs )(?<!rs\. )(?<!inr )(\d{1,3}(?:,\d{2,3})+|\d{1,6})(?![\d,]*\d)(?!\.\d)(?!\s*(?:%|cm|mm|m\b|inch|in\b|"|x\s*\d|×|gsm|ml|feet|ft|days?|weeks?|months?|years?|rs|rupees|₹|am\b|pm\b))/iu', $text, $m);
        $numbers = array_filter(array_map(fn ($n) => (int) str_replace(',', '', $n), $m[1]), fn ($n) => $n < 2020 || $n > 2035);

        return $numbers ? max($numbers) : 0;
    }

    /** @return array{0: int, 1: list<array{label: string, points: int, max: int}>} */
    private function score(array $r, array $sold): array
    {
        $asked = trim(($r['product'] ?? '').' '.$r['text']);
        $pieces = self::pieces($r['text']);
        $fits = array_intersect_key($sold, array_flip($this->words($asked)));
        $lands = array_map(fn ($c) => mb_strtolower((string) $c), (array) ($this->context->tenant()->profile['countries'] ?? []));
        $parts = [
            ['label' => 'Asks for something you sell', 'points' => min(30, 15 * count($fits)), 'max' => 30],
            ['label' => $pieces ? "Asks for {$pieces} pieces" : 'Says how many pieces', 'points' => match (true) {
                $pieces >= self::LARGE => 35, $pieces >= 20 => 20, $pieces > 0 => 10, default => 0
            }, 'max' => 35],
            ['label' => 'Explains what is needed', 'points' => count(preg_split('/\s+/u', trim($r['text']), -1, PREG_SPLIT_NO_EMPTY)) >= 6 ? 10 : 0, 'max' => 10],
            ['label' => 'Gives a company name', 'points' => $r['company'] ? 10 : 0, 'max' => 10],
            ['label' => 'Is in a country you sell to', 'points' => in_array(mb_strtolower((string) $r['country']), $lands ?: ['india'], true) ? 10 : 0, 'max' => 10],
            ['label' => 'Wrote or called you directly', 'points' => $r['kind'] === 'bought' ? 0 : 5, 'max' => 5],
        ];

        return [array_sum(array_column($parts, 'points')), $parts];
    }

    public static function label(Enquiry $e): string
    {
        return match (true) {
            self::pieces($e->text) >= self::LARGE && $e->score >= self::GOOD => 'large', $e->score >= self::GOOD => 'good', default => 'unclear'
        };
    }

    /** Our smallest order, when this buyer asks for less. With several ideal customers the smallest of them counts. */
    public static function tooFew(Enquiry $e): ?int
    {
        $pieces = self::pieces($e->text);
        $least = $pieces ? (int) Icp::min('min_order') : 0;

        return $pieces < $least ? $least : null;
    }

    /** A draft to copy. The AI never sees who asked: names, addresses and numbers are taken out first. */
    public function answer(Enquiry $e): Enquiry
    {
        $products = $this->matching($e);
        $known = json_encode([$products, $e->text], JSON_UNESCAPED_UNICODE);
        $request = $this->prompts->enquiry(['asked' => $this->hidden($e), 'product' => $e->product, 'country' => $e->country, 'city' => $e->city], $products, self::label($e) === 'unclear', self::tooFew($e));
        $body = trim($this->ai->run($request)->data['body']);
        $facts = $known.$request->prompt;
        $check = Writer::invented($facts, $body);
        $body = str_replace('[name]', $e->name ?: ($e->company ?: 'Sir or Madam'), $body);
        $e->update(['answer' => $body, 'to_check' => array_map(fn ($n) => "The number {$n} is not in your facts or in the enquiry", array_slice($check, 0, 5)) ?: null]);

        return $e;
    }

    private function hidden(Enquiry $e): string
    {
        $text = str_ireplace(array_filter([$e->name, $e->company, $e->email, $e->phone], fn ($v) => mb_strlen((string) $v) > 2), '[hidden]', $e->text);

        return preg_replace(['/[\w.+-]+@[\w-]+\.[\w.-]+/u', '#(https?://|www\.)\S+#iu', '/\+?\d[\d\s().-]{7,}\d/'], '[hidden]', $text);
    }

    /** At most three products that share words with the enquiry. */
    private function matching(Enquiry $e): array
    {
        $asked = array_flip($this->words("{$e->product} {$e->text}"));
        $best = [];
        foreach (Matches::once(Product::where('status', 'active'))->latest('id')->limit(3000)->get(['id', 'title'])->unique('title') as $p) {
            $same = count(array_intersect_key($asked, array_flip($this->words($p->title))));
            if ($same) {
                $best[$p->id] = $same;
            }
        }
        arsort($best);

        return Product::whereKey(array_slice(array_keys($best), 0, 3))->get()->map(fn ($p) => ['title' => $p->title, 'shop_price' => $p->price, 'currency' => $p->currency, 'facts' => array_slice($p->facts ?? [], 0, 10)])->all();
    }

    public function toLead(Enquiry $e): Lead
    {
        $company = $e->company ?: ($e->name ?: throw new UserError('Enter a company or a name first.'));
        $address = match ($e->source) {
            'indiamart' => 'https://seller.indiamart.com/', default => $this->context->tenant()->shop_url ?: url('/leads/enquiries')
        };

        return DB::transaction(function () use ($e, $company, $address) {
            $lead = $this->leads->add(array_filter(['company' => $company, 'country' => $e->country, 'description' => mb_substr("Asked: {$e->text}", 0, 1000), 'contact_channel' => mb_substr(implode(', ', array_filter([$e->name, $e->email, $e->phone])), 0, 250)]), $address, 'enquiry')->refresh();
            if (in_array($lead->status, ['new', 'qualified'], true)) {
                $this->leads->move($lead, $e->status === 'answered' ? 'contacted' : 'qualified');
            }
            $e->update(['status' => 'lead', 'lead_id' => $lead->id]);

            return $lead;
        });
    }

    /** How long buyers waited for an answer in the last 30 days: the middle one, so that one forgotten enquiry does not hide the rest. */
    public function speed(): array
    {
        $waits = Enquiry::whereNotNull('answered_at')->where('received_at', '>=', now()->subDays(30))->latest('received_at')->limit(1000)->get(['received_at', 'answered_at', 'created_at'])
            ->reject(fn ($e) => $e->created_at->gt($e->received_at->copy()->addDay())) // Came in long after it was written, for example with the first connection.
            ->map(fn ($e) => max(0, (int) $e->received_at->diffInMinutes($e->answered_at)));

        return ['answered' => $waits->count(), 'minutes' => $waits->isEmpty() ? null : (int) round($waits->median()), 'within_day' => $waits->filter(fn ($m) => $m <= 1440)->count(),
            'late' => Enquiry::where('status', 'new')->where('received_at', '<', now()->subDay())->count()];
    }
}

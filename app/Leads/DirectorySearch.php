<?php

namespace App\Leads;

use App\Billing\LimitReached;
use App\Models\Icp;
use App\Models\Lead;
use App\Models\Suppression;
use App\Platform\Providers;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Business listings from OpenStreetMap (ODbL: the source is stored with every lead and shown in the app). */
class DirectorySearch
{
    public const CATEGORIES = [
        'gift' => ['Gift shops', 'shop=gift'], 'interior' => ['Interior decoration', 'shop=interior_decoration'], 'houseware' => ['Housewares', 'shop=houseware'], 'furniture' => ['Furniture', 'shop=furniture'],
        'fabric' => ['Fabric shops', 'shop=fabric'], 'clothes' => ['Clothing', 'shop=clothes'], 'shoes' => ['Shoes', 'shop=shoes'], 'jewelry' => ['Jewellery', 'shop=jewelry'], 'bags' => ['Bags', 'shop=bag'],
        'craft' => ['Craft supplies', 'shop=craft'], 'art' => ['Art shops', 'shop=art'], 'toys' => ['Toys', 'shop=toys'], 'baby' => ['Baby goods', 'shop=baby_goods'], 'cosmetics' => ['Cosmetics', 'shop=cosmetics'],
        'department' => ['Department stores', 'shop=department_store'], 'wholesale' => ['Wholesalers', 'shop=wholesale'], 'garden' => ['Garden centres', 'shop=garden_centre'], 'tea' => ['Tea shops', 'shop=tea'],
        'spices' => ['Spice shops', 'shop=spices'], 'organic' => ['Health food', 'shop=health_food'], 'sports' => ['Sports shops', 'shop=sports'], 'electronics' => ['Electronics', 'shop=electronics'], 'hotel' => ['Hotels', 'tourism=hotel'],
    ];

    public function __construct(private Leads $leads) {}

    /** @return array{search: string, results: list<array>} */
    public function search(string $category, string $countryCode, string $country, ?string $city): array
    {
        Providers::assertReady('directory');
        [$label, $tag] = self::CATEGORIES[$category];
        [$key, $value] = explode('=', $tag);
        $query = "[out:json][timeout:25];area[\"ISO3166-1\"=\"{$countryCode}\"][\"admin_level\"=\"2\"]->.c;";
        if ($city) {
            $name = addcslashes(preg_replace('/[\x00-\x1f]/', '', $city), '"\\');
            $query .= "rel[\"boundary\"=\"administrative\"][\"name\"=\"{$name}\"](area.c);map_to_area->.c;";
        }
        $elements = $this->query($query."nwr[\"{$key}\"=\"{$value}\"][\"name\"](area.c);out center tags 100;");

        $found = [];
        foreach ($elements as $e) {
            $t = $e['tags'] ?? [];
            $website = $t['website'] ?? $t['contact:website'] ?? null;
            $website = $website && preg_match('#^(https?://)?[^\s/]+\.[^\s]+$#i', $website) ? mb_substr($website, 0, 250) : null;
            $dedupe = Leads::key($t['name'], $website, $country);
            $found[$dedupe] ??= [
                'id' => "{$e['type']}/{$e['id']}", 'key' => $dedupe, 'company' => mb_substr($t['name'], 0, 250), 'website' => $website, 'country' => $country, 'business_type' => $label,
                'contact_channel' => mb_substr($t['email'] ?? $t['contact:email'] ?? $t['phone'] ?? $t['contact:phone'] ?? '', 0, 250) ?: null,
                'city' => $t['addr:city'] ?? $city, 'source_url' => "https://www.openstreetmap.org/{$e['type']}/{$e['id']}",
            ];
        }
        $keys = array_map('strval', array_keys($found));
        $known = Lead::whereIn('dedupe_key', $keys)->pluck('dedupe_key')->all();
        $blocked = Suppression::whereIn('dedupe_key', $keys)->pluck('dedupe_key')->all();
        // Companies on the do-not-contact list are not even offered.
        $results = array_values(array_filter($found, fn ($r) => ! in_array($r['key'], $blocked, true)));
        $search = Str::random(40);
        Cache::put($this->cacheKey($search), array_column($results, null, 'id'), 3600);

        return ['search' => $search, 'results' => array_map(fn ($r) => ['known' => in_array($r['key'], $known, true)] + $r, $results)];
    }

    /**
     * @param  list<string>  $ids
     * @return array{saved: list<int>, skipped: list<string>}
     */
    public function save(string $search, array $ids, ?Icp $icp): array
    {
        $results = Cache::get($this->cacheKey($search)) ?? throw new UserError('These results are too old. Search again.');
        $saved = [];
        $skipped = [];
        foreach (array_unique($ids) as $id) {
            if (! $r = $results[$id] ?? null) {
                continue;
            }
            try {
                $saved[] = $this->leads->add(collect($r)->only(['company', 'website', 'country', 'business_type', 'contact_channel'])->all(), $r['source_url'], 'openstreetmap', $icp, ['title' => $r['company'], 'description' => implode(', ', array_filter([$r['business_type'], $r['city'], $r['country']]))])->id;
            } catch (LimitReached $e) {
                $skipped[] = $e->getMessage();
                break;
            } catch (UserError $e) {
                $skipped[] = "{$r['company']}: {$e->getMessage()}";
            }
        }

        return ['saved' => $saved, 'skipped' => $skipped];
    }

    public function ping(): string
    {
        if (! config('growvia.directory.endpoint')) {
            throw new UserError('Enter the Overpass address first and save it.');
        }
        $this->query('[out:json][timeout:10];node(1);out ids 1;');

        return 'Working. The directory answered.';
    }

    private function query(string $query): array
    {
        try {
            $response = Http::timeout(40)->connectTimeout(8)->withoutRedirecting()->withUserAgent('CommercePilot/1.0')->asForm()->post(config('growvia.directory.endpoint'), ['data' => $query]);
        } catch (ConnectionException) {
            throw new UserError('The directory did not respond. Try again later.');
        }
        if (! $response->successful() || ! is_array($response->json('elements'))) {
            throw new UserError($response->status() === 429 ? 'The directory is busy. Try again in a minute.' : "The directory could not answer (error {$response->status()}).");
        }
        // Overpass reports timeouts inside a successful answer.
        if (str_contains((string) $response->json('remark'), 'error')) {
            throw new UserError('The search was too large. Add a city.');
        }

        return $response->json('elements');
    }

    private function cacheKey(string $search): string
    {
        return 'directory:'.app(TenantContext::class)->id().":{$search}";
    }
}

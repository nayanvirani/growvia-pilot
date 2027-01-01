<?php

namespace App\Leads;

use App\Models\ChannelAccount;
use App\Platform\Trouble;
use App\Stores\ApiCalls;
use App\Stores\ConnectorException;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Reads the enquiries of a seller from IndiaMART with the seller's own key. Nothing is ever sent there. */
class IndiaMart
{
    use ApiCalls;

    public const PROVIDER = 'indiamart';

    /** IndiaMART wants five minutes between two calls and shows at most seven days at once. */
    public const REST_MINUTES = 5;

    public const EVERY_MINUTES = 15;

    private const DAYS = 7;

    private const KINDS = ['W' => 'asked', 'P' => 'called', 'B' => 'bought', 'BIZ' => 'looked', 'WA' => 'whatsapp'];

    public function __construct(private Enquiries $enquiries) {}

    /** The first reading is also the test of the key, because a second call would have to wait. */
    public function connect(string $key): array
    {
        $now = CarbonImmutable::now();
        $rows = $this->pull($key, $now->subDays(self::DAYS), $now);
        $account = ChannelAccount::updateOrCreate(['provider' => self::PROVIDER, 'external_id' => 'key'], ['name' => 'IndiaMART', 'credentials' => ['key' => $key], 'status' => 'connected', 'last_error' => null, 'synced_at' => $now, 'selected' => ['until' => $now->toIso8601String()]] + Trouble::FINE);
        Audit::log('channel.connected', 'IndiaMART', ['provider' => self::PROVIDER]);

        return ['id' => $account->id, 'found' => $this->enquiries->save(self::PROVIDER, $rows)];
    }

    public function read(ChannelAccount $account): void
    {
        if ($account->synced_at?->gt(now()->subMinutes(self::REST_MINUTES))) {
            return;
        }
        $now = CarbonImmutable::now();
        $from = isset($account->selected['until']) ? CarbonImmutable::parse($account->selected['until'])->subMinutes(self::REST_MINUTES) : $now->subDays(self::DAYS);
        $to = min($from->addDays(self::DAYS), $now);
        $account->update(['synced_at' => $now]); // First, so a failure waits its turn too.
        try {
            $rows = $this->pull($account->credentials['key'], $from, $to);
        } catch (ConnectorException $e) {
            $account->update(['last_error' => $e->getMessage()] + ($e->type === 'revoked' ? ['status' => 'needs_reconnect'] : []));
            match ($e->type) {
                'revoked' => Trouble::tell($account, 'IndiaMART needs a new key.', '/connect/indiamart'), 'rate_limit' => null, default => Trouble::began($account)
            };

            return;
        }
        $this->enquiries->save(self::PROVIDER, $rows);
        $account->update(['last_error' => null, 'selected' => ['until' => $to->toIso8601String()]]);
        Trouble::over($account, 'IndiaMART', '/connect/indiamart');
    }

    /** @return list<array> */
    private function pull(string $key, CarbonInterface $from, CarbonInterface $to): array
    {
        $time = fn ($t) => $t->setTimezone('Asia/Kolkata')->format('d-m-YH:i:s');
        try {
            $json = $this->call('IndiaMART', fn ($http) => $http->get('https://mapi.indiamart.com/wservce/crm/crmListing/v2/', ['glusr_crm_key' => $key, 'start_time' => $time($from), 'end_time' => $time($to)]));
        } catch (ConnectorException $e) {
            throw $e->type === 'revoked' ? $this->wrongKey() : $e;
        }
        // IndiaMART also reports problems inside an answer that looks fine.
        $code = (int) ($json['CODE'] ?? 0);
        $rows = match (true) {
            $code === 200 => $json['RESPONSE'] ?? [],
            $code === 204, $json === [] => [],
            $code === 401 => throw $this->wrongKey(),
            $code === 429 => throw new ConnectorException('IndiaMART wants five minutes between two readings. Wait a little and try again.', 'rate_limit', 300),
            default => throw new ConnectorException('IndiaMART did not give the enquiries. '.mb_substr((string) ($json['MESSAGE'] ?? ''), 0, 200), 'retryable'),
        };

        return array_values(array_map(fn ($r) => [
            'external_id' => mb_substr((string) $r['UNIQUE_QUERY_ID'], 0, 64), 'kind' => self::KINDS[$r['QUERY_TYPE'] ?? ''] ?? null,
            'received_at' => empty($r['QUERY_TIME']) ? now() : CarbonImmutable::parse($r['QUERY_TIME'], 'Asia/Kolkata')->utc(),
            'name' => $r['SENDER_NAME'] ?? null, 'company' => $r['SENDER_COMPANY'] ?? null, 'email' => $r['SENDER_EMAIL'] ?? null, 'phone' => $r['SENDER_MOBILE'] ?? null, 'city' => $r['SENDER_CITY'] ?? null, 'country' => $r['SENDER_COUNTRY_ISO'] ?? null,
            'product' => $r['QUERY_PRODUCT_NAME'] ?? null, 'text' => ($r['QUERY_MESSAGE'] ?? '') ?: ($r['SUBJECT'] ?? ''),
        ], array_filter($rows, fn ($r) => is_array($r) && ! empty($r['UNIQUE_QUERY_ID']))));
    }

    private function wrongKey(): ConnectorException
    {
        return new ConnectorException('IndiaMART does not accept this key. It may be wrong, or it ended because it was not used for a week. Make a new one.', 'revoked');
    }
}

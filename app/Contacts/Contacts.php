<?php

namespace App\Contacts;

use App\Models\Contact;
use App\Support\Csv;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/** The shop's customers. Only people the file marks as having agreed can ever be sent to an e-mail audience. */
class Contacts
{
    /** Column names of our own template, Shopify and WooCommerce exports. */
    private const COLUMNS = [
        'consent' => ['consent', 'accepts email marketing', 'accepts marketing', 'email marketing', 'subscribed'],
        'name' => ['name', 'full name', 'customer name'],
        'country' => ['country', 'default address country code', 'country code', 'default address country', 'country / region'],
        'orders' => ['orders', 'total orders', 'orders count'],
    ];

    public function __construct(private TenantContext $context) {}

    /** What the shop says about one customer. A yes never brings back somebody who said no here. */
    public static function heard(string $email, ?string $name, bool $agreed): void
    {
        $email = mb_strtolower(trim($email));
        if (mb_strlen($email) > 190 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $known = Contact::where('email', $email)->first();
        if (! $known) {
            $agreed && Contact::create(['email' => $email, 'name' => Str::limit((string) $name, 250, '') ?: null, 'status' => 'subscribed', 'consent_at' => now(), 'source' => 'shop']);
        } elseif ($agreed ? $known->status === 'no_consent' : $known->status === 'subscribed') {
            $known->update($agreed ? ['status' => 'subscribed', 'consent_at' => now(), 'source' => 'shop'] : ['status' => 'unsubscribed', 'consent_at' => null]);
        }
    }

    /** @return array{saved: int, subscribed: int, skipped: int, has_consent: bool} */
    public function import(UploadedFile $file): array
    {
        $rows = Csv::read($file, ['email'], 20000);
        $column = fn (string $key) => array_find(self::COLUMNS[$key], fn ($c) => array_key_exists($c, $rows[0] ?? []));
        $columns = array_combine(array_keys(self::COLUMNS), array_map($column, array_keys(self::COLUMNS)));
        $now = now();
        $people = [];
        $skipped = 0;
        foreach ($rows as $row) {
            $email = mb_strtolower($row['email']);
            if (mb_strlen($email) > 190 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $skipped++;

                continue;
            }
            $value = fn (string $key) => $columns[$key] ? $row[$columns[$key]] : '';
            $people[$email] = [
                'name' => Str::limit($value('name') ?: trim(($row['first name'] ?? '').' '.($row['last name'] ?? '')), 250, '') ?: null, 'country' => Str::limit($value('country'), 80, '') ?: null,
                'orders' => min(4_000_000, max(0, (int) $value('orders'))), 'agreed' => $columns['consent'] ? in_array(mb_strtolower($value('consent')), ['yes', 'y', 'true', '1', 'subscribed'], true) : null,
            ];
        }
        $subscribed = 0;
        foreach (array_chunk($people, 500, true) as $part) {
            $known = Contact::whereIn('email', array_keys($part))->get(['email', 'status', 'consent_at'])->keyBy('email');
            $save = [];
            foreach ($part as $email => $p) {
                $old = $known[$email] ?? null;
                $status = match (true) {
                    $old?->status === 'unsubscribed' => 'unsubscribed', // A file can never bring someone back who said no.
                    $p['agreed'] === true => 'subscribed',
                    $p['agreed'] === false && $old?->status === 'subscribed' => 'unsubscribed',
                    default => $old->status ?? 'no_consent',
                };
                $subscribed += $status === 'subscribed' ? 1 : 0;
                $save[] = ['tenant_id' => $this->context->id(), 'email' => $email, 'buyer' => Buyer::key($this->context->id(), $email), 'name' => $p['name'], 'country' => $p['country'], 'orders' => $p['orders'], 'status' => $status, 'consent_at' => $status === 'subscribed' ? ($old->consent_at ?? $now) : null, 'created_at' => $now, 'updated_at' => $now];
            }
            Contact::upsert($save, ['tenant_id', 'email'], ['name', 'country', 'orders', 'status', 'consent_at', 'updated_at']);
        }

        return ['saved' => count($people), 'subscribed' => $subscribed, 'skipped' => $skipped, 'has_consent' => $columns['consent'] !== null];
    }
}

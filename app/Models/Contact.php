<?php

namespace App\Models;

use App\Contacts\Buyer;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A customer of the shop. Never sent to an AI. */
class Contact extends Model
{
    use BelongsToTenant;

    protected static function booted(): void
    {
        static::saving(fn (self $c) => $c->isDirty('email') ? $c->buyer = Buyer::key($c->tenant_id ?? app(TenantContext::class)->id(), $c->email) : null);
    }

    protected function casts(): array
    {
        return ['consent_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    /** @param array{search?: ?string, status?: ?string, country?: ?string, orders?: ?string} $f */
    public static function filtered(array $f): Builder
    {
        return self::query()->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['country'] ?? null, fn ($q, $v) => $q->where('country', $v))
            ->when($f['orders'] ?? null, fn ($q, $v) => $q->where('orders', ['none' => '=', 'once' => '=', 'repeat' => '>'][$v], $v === 'none' ? 0 : 1))
            ->when($f['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->whereLike('email', "%{$v}%")->orWhereLike('name', "%{$v}%")));
    }

    /** People who agreed and are not in this audience yet. */
    public static function toSend(string $audience, array $group): Builder
    {
        return self::filtered($group)->where('status', 'subscribed')->where(fn ($q) => $q->whereNull('sent_to')->orWhere('sent_to', '!=', $audience));
    }
}

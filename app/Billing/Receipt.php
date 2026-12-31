<?php

namespace App\Billing;

use App\Models\CreditTopup;
use App\Models\Payment;
use App\Models\Tenant;

/** What a customer gets for money that was collected by hand. */
class Receipt
{
    /** The workspace must be the active one. Voided entries are only for super admins. */
    public static function of(Tenant $tenant, string $kind, int $id, bool $voided = false): array
    {
        abort_unless(in_array($kind, ['payment', 'credits'], true), 404);
        $row = ($kind === 'credits' ? CreditTopup::query() : Payment::with('plan:id,name'))->where('amount', '>', 0)->when(! $voided, fn ($q) => $q->whereNull('voided_at'))->findOrFail($id);

        return [
            'number' => self::number($row), 'paid_on' => $row->paid_on->toDateString(), 'voided' => $row->voided_at !== null,
            'from' => config('growvia.billing.receipt_from') ?: config('app.name'), 'to' => $tenant->billing_details ?: $tenant->name, 'workspace' => $tenant->name,
            'item' => $kind === 'credits' ? number_format($row->credits).' extra AI credits' : "{$row->plan->name} plan",
            'cycle' => $kind === 'credits' ? null : [$row->cycle_start->toDateString(), $row->cycle_end->toDateString()],
            'amount' => $row->amount, 'currency' => $row->currency, 'method' => $row->method, 'reference' => $row->reference, 'support_email' => config('growvia.support_email'),
        ];
    }

    public static function number(Payment|CreditTopup $row): string
    {
        return ($row instanceof CreditTopup ? 'C-' : 'P-').str_pad((string) $row->id, 6, '0', STR_PAD_LEFT);
    }

    /** Its page in the workspace. */
    public static function path(Payment|CreditTopup $row): string
    {
        return '/settings/plan/receipt/'.($row instanceof CreditTopup ? 'credits' : 'payment')."/{$row->id}";
    }
}

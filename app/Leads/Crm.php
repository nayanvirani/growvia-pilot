<?php

namespace App\Leads;

use App\Approvals\Approvals;
use App\Channels\HubSpotChannel;
use App\Guard\Rules;
use App\Models\Approval;
use App\Models\ChannelAccount;
use App\Models\Lead;
use App\Platform\Features;
use App\Platform\Providers;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;

/**
 * Sends a company to the customer list of the owner. A new company is added. In one that is already there only
 * empty fields are filled and the stage moves forward, so nothing a salesperson wrote is ever replaced.
 */
class Crm
{
    private const PROVIDER = 'hubspot';

    /** Stages as HubSpot knows them, from first to last. */
    private const ORDER = ['subscriber', 'lead', 'marketingqualifiedlead', 'salesqualifiedlead', 'opportunity', 'customer', 'evangelist'];

    private const STAGE = ['new' => 'lead', 'qualified' => 'lead', 'contacted' => 'lead', 'replied' => 'lead', 'opportunity' => 'opportunity', 'won' => 'customer'];

    public function __construct(private TenantContext $context, private HubSpotChannel $crm, private Approvals $approvals, private Rules $rules) {}

    public function account(): ?ChannelAccount
    {
        return Providers::ready(self::PROVIDER) && Features::on('crm', $this->context->tenant()) ? ChannelAccount::where('provider', self::PROVIDER)->where('status', 'connected')->orderBy('id')->first() : null;
    }

    public static function open(Lead $lead): ?Approval
    {
        return Approval::where('action_type', 'update_crm')->whereIn('status', ['pending', 'approved', 'executing'])->where('payload->lead_id', $lead->id)->first();
    }

    /** Null when HubSpot already knows everything. */
    public function request(Lead $lead, ?int $userId = null, ?string $reason = null): ?Approval
    {
        $account = $this->account() ?? throw new UserError('Connect HubSpot first.');
        $this->assertAllowed($lead);
        if ($open = self::open($lead)) {
            return $open;
        }
        [$found, $new] = $this->plan($account, $lead);
        if (! $new) {
            $this->remember($lead, $account, $found['id']);

            return null;
        }
        $approval = Approval::create(['requested_by' => $userId, 'action_type' => 'update_crm', 'risk' => Rules::WORK['crm'], 'title' => mb_substr(($found ? 'Update in HubSpot: ' : 'Add to HubSpot: ').$lead->company, 0, 250), 'reason' => $reason,
            'payload' => ['lead_id' => $lead->id, 'account_id' => $account->id, 'account' => $account->name, 'id' => $found['id'] ?? null, 'before' => array_intersect_key($found['properties'] ?? [], $new), 'after' => $new]])->refresh();
        Audit::log('approval.requested', $approval->title);
        if ($userId === null && $this->rules->alone($approval)) {
            $this->approvals->decide($approval, true, 'Done by your rules for the AI agent', byRule: true);
        }

        return $approval->refresh();
    }

    /** Runs after approval. HubSpot is read again, and only what was approved and is still empty there is written. */
    public function apply(Approval $approval): void
    {
        $p = $approval->payload;
        $account = $this->account();
        if (! $account || $account->id !== $p['account_id']) {
            throw new UserError('HubSpot is not connected any more. Nothing was changed.');
        }
        $lead = Lead::find($p['lead_id']) ?? throw new UserError('The company was removed.');
        $this->assertAllowed($lead);
        [$found, $new] = $this->plan($account, $lead, $p['id']);
        $fields = array_intersect_key($p['after'], $new);
        if (! $found && $p['id']) {
            throw new UserError('Somebody deleted this company in HubSpot, so nothing was done.');
        }
        $id = $fields ? $this->crm->save($account, $found['id'] ?? null, $fields) : $found['id'];
        $this->remember($lead, $account, $id);
    }

    /** @return array{0: array{id: string, properties: array}|null, 1: array<string, string>} the company there, and what is new */
    private function plan(ChannelAccount $account, Lead $lead, ?string $id = null): array
    {
        $domain = $lead->website ? Leads::key($lead->company, $lead->website, null) : null;
        $ours = array_filter([
            'name' => $lead->company, 'domain' => $domain, 'country' => $lead->country, 'description' => trim(($lead->business_type ? "{$lead->business_type}. " : '').$lead->description), 'lifecyclestage' => self::STAGE[$lead->status] ?? null,
        ], fn ($v) => $v !== null && $v !== '');
        $found = $this->crm->find($account, $id ?? (($lead->crm['account'] ?? null) === $account->id ? $lead->crm['id'] : null), $domain, $lead->company);
        $theirs = $found['properties'] ?? [];
        $new = array_filter($ours, fn ($v, $k) => empty($theirs[$k]) || ($k === 'lifecyclestage' && self::further($theirs[$k], $v)), ARRAY_FILTER_USE_BOTH);

        return [$found, $new];
    }

    /** A stage the owner made up is never touched. */
    private static function further(string $now, string $new): bool
    {
        $at = array_search($now, self::ORDER, true);

        return $at !== false && array_search($new, self::ORDER, true) > $at;
    }

    private function assertAllowed(Lead $lead): void
    {
        if ($lead->status === 'suppressed') {
            throw new UserError('This company is on your do-not-contact list.');
        }
    }

    private function remember(Lead $lead, ChannelAccount $account, string $id): void
    {
        $lead->update(['crm' => ['account' => $account->id, 'id' => $id, 'url' => HubSpotChannel::address($account, $id), 'at' => now()->toIso8601String()]]);
    }
}

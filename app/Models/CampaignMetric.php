<?php

namespace App\Models;

use App\Stores\Markets;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class CampaignMetric extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['figures' => 'array'];
    }

    /** Every ad that counts for the last 30 days. An uploaded report counts until it is five weeks old. */
    public static function ads(): Collection
    {
        $oldest = now()->subDays(35)->toDateString();

        return self::where('source', 'like', '%_ads')->orderBy('id')->limit(2000)->get(['id', 'source', 'campaign_name', 'figures'])->filter(fn ($m) => ($m->figures['to'] ?? $oldest) >= $oldest)->values();
    }

    /** Who ran the ad, for people. */
    public static function from(string $source): string
    {
        return match ($source) {
            'meta_ads' => 'Meta', 'google_ads' => 'Google', default => Markets::name(substr($source, 0, -4)),
        };
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\LegalText;
use App\Models\Plan;
use App\Platform\Legal;
use App\Platform\Providers;

/** What visitors can read without an account. */
class PublicController extends Controller
{
    public function site()
    {
        abort_unless(config('growvia.site.enabled'), 404);

        return [
            'headline' => config('growvia.site.headline'), 'intro' => config('growvia.site.intro'), 'support_email' => config('growvia.support_email'),
            'registration_open' => (bool) config('growvia.registration_open'), 'trial_days' => (int) config('growvia.billing.trial_days'), 'legal' => Legal::current(),
            'works_with' => array_map(Providers::name(...), array_values(array_filter([...Providers::STORES, ...Providers::CHANNELS], Providers::ready(...)))),
            'plans' => Plan::where('active', true)->orderBy('sort')->get(['id', 'name', 'price_inr', 'description', 'limits']),
        ];
    }

    public function legal(string $kind)
    {
        return LegalText::where('kind', $kind)->latest('id')->firstOrFail(['id', 'kind', 'body', 'published_at']);
    }
}

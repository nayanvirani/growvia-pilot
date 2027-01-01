<?php

namespace App\Http\Controllers;

use App\Leads\Enquiries;
use App\Models\Tenant;
use App\Platform\Features;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Takes an enquiry from the contact form on a customer's own website. */
class ContactFormController extends Controller
{
    public function __invoke(string $key, Request $request, TenantContext $context, Enquiries $enquiries)
    {
        $tenant = Tenant::with('plan')->where('form_key', $key)->first();
        abort_unless($tenant?->status === 'active' && Features::on('enquiries', $tenant), 404);
        $check = Validator::make($request->all(), ['name' => 'required|string|max:120', 'email' => 'required|email|max:190', 'phone' => 'nullable|string|max:40', 'company' => 'nullable|string|max:190', 'message' => 'required|string|max:5000']);
        if ($check->fails()) {
            return $this->page('Please check the form', $check->errors()->first().' Go back and try again.', 422);
        }
        // People never see this field. Only a program fills it in, and it gets the same answer.
        if (! $request->filled('homepage')) {
            $d = $check->validated();
            // The same message sent twice on one day is kept once.
            $id = hash('sha256', mb_strtolower($d['email']).$d['message'].now()->toDateString());
            $context->run($tenant, fn () => $enquiries->save('website', [['external_id' => $id, 'text' => $d['message'], 'kind' => 'asked', 'received_at' => now()] + $d]));
        }

        return $this->page('Thank you', 'Your message has arrived. We will answer as soon as we can.');
    }

    private function page(string $title, string $text, int $status = 200)
    {
        return response('<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><meta name="robots" content="noindex"><title>'.e($title).'</title><body><h1>'.e($title).'</h1><p>'.e(Str::limit($text, 300)).'</p></body></html>', $status);
    }
}

<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\PushDevice;
use App\Platform\Devices;
use App\Platform\Push;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Messages on the phone. Everybody decides only about their own phones. */
class PhoneController extends Controller
{
    public function index(Request $request)
    {
        return ['key' => Push::key(), 'kinds' => Push::KINDS, 'devices' => PushDevice::where('user_id', $request->user()->id)->latest('id')->get(['id', 'name', 'hash', 'kinds', 'quiet', 'sent_at'])];
    }

    public function save(Request $request, TenantContext $context)
    {
        $d = $request->validate(['endpoint' => 'required|string|max:1000', 'kinds' => 'required|array|min:1', 'kinds.*' => ['distinct', Rule::in(array_keys(Push::KINDS))], 'quiet' => 'required|boolean'], ['kinds.required' => 'Choose at least one kind of message, or switch messages off.']);
        if (! Push::known($d['endpoint'])) {
            throw new UserError('This browser uses a message service that is not supported.');
        }
        $hash = hash('sha256', $d['endpoint']);
        $mine = $request->user()->id;
        $old = PushDevice::acrossTenants()->where('hash', $hash)->first();
        if (! $old && PushDevice::acrossTenants()->where('user_id', $mine)->count() >= 10) {
            throw new UserError('10 phones and browsers get messages already. Remove one first.');
        }
        // A browser belongs to the person and the workspace that switched it on last.
        $old?->delete();
        PushDevice::create(['user_id' => $mine, 'endpoint' => $d['endpoint'], 'hash' => $hash, 'name' => Devices::name($request->userAgent()), 'kinds' => array_values($d['kinds']), 'quiet' => $d['quiet']]);

        return $this->index($request);
    }

    public function test(Request $request, PushDevice $device)
    {
        $this->mine($request, $device)->update(['message' => 'It works. Messages arrive on this phone.', 'link' => '/settings/phone', 'sent_at' => now()]);
        if (! rescue(fn () => Push::knock($device), false)) {
            throw new UserError('The message could not be sent. Switch messages off and on again on that phone.');
        }

        return response()->noContent();
    }

    public function forget(Request $request, PushDevice $device)
    {
        $this->mine($request, $device)->delete();

        return $this->index($request);
    }

    private function mine(Request $request, PushDevice $device): PushDevice
    {
        abort_if($device->user_id !== $request->user()->id, 404);

        return $device;
    }

    /** What the phone shows. It knows only its own address, and the person must still be signed in. */
    public function message(Request $request)
    {
        $d = PushDevice::acrossTenants()->where('user_id', $request->user()->id)->where('hash', $request->validate(['d' => 'required|string|size:64'])['d'])->firstOrFail();

        return ['title' => config('app.name'), 'body' => $d->message, 'link' => $d->link ?? '/', 'tenant' => $d->tenant_id];
    }
}

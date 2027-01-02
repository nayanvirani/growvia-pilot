<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Jobs\ReadMailbox;
use App\Leads\Mailbox;
use App\Models\ChannelAccount;
use App\Models\Lead;
use App\Platform\Providers;
use App\Support\UserError;
use Illuminate\Http\Request;

/** The own mailbox of a workspace, from which approved messages to companies go out. */
class MailboxController extends Controller
{
    public function __construct(private Mailbox $mailbox) {}

    public function save(Request $request)
    {
        Providers::assertReady(Mailbox::PROVIDER);
        $host = ['required', 'string', 'max:190', 'regex:/^(?=.*[a-z])[a-z0-9]([a-z0-9.-]*[a-z0-9])?\.[a-z]{2,}$/i'];
        $account = $this->mailbox->connect($request->validate(['address' => 'required|email|max:190', 'user' => 'required|string|max:190', 'password' => 'required|string|max:250', 'smtp' => $host, 'imap' => $host, 'port' => 'required|integer|in:465,587'] + $this->look(),
            ['smtp.regex' => 'Write the name of the server, for example smtp.gmail.com', 'imap.regex' => 'Write the name of the server, for example imap.gmail.com']));

        return $account->only(['id', 'status']);
    }

    public function change(Request $request)
    {
        return $this->mailbox->change($request->validate($this->look()))->only(['id', 'selected']);
    }

    private function look(): array
    {
        return ['name' => ['required', 'string', 'max:120', 'not_regex:/[\r\n<>"]/'], 'signature' => 'required|string|min:5|max:1000', 'a_day' => 'required|integer|between:1,'.Mailbox::MOST_A_DAY];
    }

    public function read()
    {
        $account = ChannelAccount::where('provider', Mailbox::PROVIDER)->where('status', 'connected')->firstOrFail();
        if ($account->synced_at?->gt(now()->subMinute())) {
            throw new UserError('Your mailbox was read a moment ago.');
        }
        ReadMailbox::dispatch($account->id, $account->tenant_id);

        return response()->noContent();
    }

    public function cancel(Lead $lead)
    {
        $this->mailbox->cancel($lead);

        return response()->noContent();
    }
}

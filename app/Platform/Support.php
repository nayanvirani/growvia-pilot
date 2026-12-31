<?php

namespace App\Platform;

use App\Models\Admin;
use App\Models\SupportRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\PlatformNotice;
use App\Notifications\RequestAnswered;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Notification;

/** Requests from workspaces to the people who run the platform, and their answers. */
class Support
{
    private const MOST_OPEN = 10;

    private const TITLES = ['payment' => 'says it has paid', 'plan' => 'asks for another plan', 'credits' => 'asks for AI credits', 'question' => 'has a question'];

    public function __construct(private TenantContext $context) {}

    /** @param array<string, mixed> $data */
    public function open(User $user, array $data): SupportRequest
    {
        $tenant = $this->context->tenant();
        if ($tenant->parent_id) {
            throw new UserError('Your agency manages this workspace. Ask them directly.');
        }
        if (SupportRequest::where('status', 'open')->count() >= self::MOST_OPEN) {
            throw new UserError('You already have '.self::MOST_OPEN.' open requests. Wait for an answer first.');
        }
        $request = SupportRequest::create($data + ['user_id' => $user->id]);
        Audit::log('support.asked', $data['kind']);
        rescue(fn () => Notification::send(Admin::where('active', true)->get(), new PlatformNotice("{$tenant->name} ".self::TITLES[$data['kind']], mb_substr($data['message'] ?? '', 0, 500) ?: 'Open the request to see the details.', '/admin/requests')));

        return $request;
    }

    /** Closes a request and tells the person who asked. Does nothing when somebody else answered first. */
    public function answer(Tenant $tenant, int $id, Admin $admin, string $answer): bool
    {
        return $this->context->run($tenant, function () use ($tenant, $id, $admin, $answer) {
            $closed = SupportRequest::whereKey($id)->where('status', 'open')->update(['status' => 'done', 'answer' => $answer, 'answered_by' => $admin->id, 'answered_at' => now()]);
            if (! $closed) {
                return false;
            }
            Audit::alert('Support answered your request.', 'info', '/help');
            // Somebody who has left the workspace gets no more e-mail about it.
            $user = $tenant->users()->find(SupportRequest::whereKey($id)->value('user_id'));
            $user && rescue(fn () => $user->notify(new RequestAnswered($tenant->name, $answer)));

            return true;
        });
    }
}

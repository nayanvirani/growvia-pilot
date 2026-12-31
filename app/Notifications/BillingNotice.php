<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class BillingNotice extends Message
{
    public function __construct(private string $workspace, private string $message) {}

    public function toMail(object $notifiable): MailMessage
    {
        $mail = $this->mail("{$this->workspace}: your plan")->line($this->message)->action('See how to renew', url('/settings/plan'));
        $support = config('growvia.support_email');

        return $support ? $mail->line("Questions? Write to {$support}.") : $mail;
    }
}

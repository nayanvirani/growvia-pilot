<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/** The plan is about to end or has ended: what happens, until when, and how to pay. */
class BillingNotice extends Message
{
    /** @param list<string> $facts */
    public function __construct(private string $workspace, private string $message, private array $facts = [], private bool $claimed = false) {}

    public function toMail(object $notifiable): MailMessage
    {
        $mail = $this->mail("{$this->workspace}: your plan")->line($this->message)->lines($this->facts);
        $pay = trim((string) config('growvia.billing.instructions'));
        if ($this->claimed) {
            $mail->line('You told us that you have paid. We are checking it, so you do not need to do anything now.');
        } elseif ($pay !== '') {
            $mail->line('How to pay:')->lines(preg_split('/\R+/', $pay))->line('Then press “I have paid” in the app and give the reference.');
        }
        $mail->action($this->claimed ? 'See your plan' : 'See how to renew', url('/settings/plan'));
        $support = config('growvia.support_email');

        return $support ? $mail->line("Questions? Write to {$support}.") : $mail;
    }
}

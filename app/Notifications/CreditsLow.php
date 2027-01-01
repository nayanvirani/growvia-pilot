<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class CreditsLow extends Message
{
    public function __construct(private string $workspace, private int $left, private bool $client) {}

    public function toMail(object $notifiable): MailMessage
    {
        $mail = $this->mail($this->left ? "{$this->workspace}: {$this->left} AI credits left this month" : "{$this->workspace}: the AI credits of this month are used up")
            ->line($this->left ? 'When they are gone, the agent waits until next month. Your shop, your planned posts and your approvals go on as usual.' : 'The agent waits until next month. Your shop, your planned posts and your approvals go on as usual.');

        return $this->client ? $mail->line('Ask your agency if you need more.')->action('See what was used', url('/')) : $mail->line('A top-up or a bigger plan gives you more at once.')->action('See your plan', url('/settings/plan'));
    }
}

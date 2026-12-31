<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class ResetPassword extends Message
{
    public function __construct(private string $token)
    {
        $this->urgent();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail('Choose a new password')->line('You asked for a new password.')->action('Choose a new password', url('/reset-password').'?'.http_build_query(['token' => $this->token, 'email' => $notifiable->email]))
            ->line('The link works for 60 minutes. If this was not you, ignore this e-mail. Nothing changes.');
    }
}

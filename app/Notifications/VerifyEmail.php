<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\URL;

class VerifyEmail extends Message
{
    public function __construct()
    {
        $this->urgent();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $link = URL::temporarySignedRoute('verification.verify', now()->addDay(), ['id' => $notifiable->getKey(), 'hash' => sha1($notifiable->email)]);

        return $this->mail('Confirm your e-mail address')->line('Press the button to confirm this address. Then your AI agent can start with your shop.')->action('Confirm my address', $link)->line('The link works for 24 hours. If you did not create an account, ignore this e-mail.');
    }
}

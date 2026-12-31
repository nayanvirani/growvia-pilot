<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/** Goes to the old address, so a change by somebody else does not stay unnoticed. */
class EmailChanged extends Message
{
    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail('Your sign-in address was changed')->line('Your account now uses another e-mail address, and this one no longer works for signing in.')->line('Was this not you? Contact support right away.');
    }
}

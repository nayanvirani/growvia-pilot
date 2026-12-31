<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/** The last e-mail somebody gets, so a deletion by somebody else does not stay unnoticed. */
class AccountDeleted extends Message
{
    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail('Your account was deleted')->line('Your account and your sign-in were deleted, as you asked. You get no more e-mails from us.')->line('Was this not you? Contact support right away.');
    }
}

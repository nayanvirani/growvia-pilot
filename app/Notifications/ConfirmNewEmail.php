<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\URL;

/** Goes to the new address. The old one stays in use until the link is opened. */
class ConfirmNewEmail extends Message
{
    public function __construct(private int $userId, private string $email)
    {
        $this->urgent();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $link = URL::temporarySignedRoute('email.confirm', now()->addDay(), ['id' => $this->userId, 'hash' => sha1($this->email)]);

        return $this->mail('Confirm your new e-mail address')->line('Press the button to use this address for signing in.')->action('Use this address', $link)->line('The link works for 24 hours. If you did not ask for this, ignore this e-mail and nothing changes.');
    }
}

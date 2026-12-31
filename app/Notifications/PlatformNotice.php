<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/** Tells super admins about something only they can fix. */
class PlatformNotice extends Message
{
    public function __construct(private string $title, private string $text, private string $link) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail($this->title)->lines(explode("\n", $this->text))->action('Open', url($this->link));
    }
}

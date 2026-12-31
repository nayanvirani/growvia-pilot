<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class RequestAnswered extends Message
{
    public function __construct(private string $workspace, private string $answer) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail("{$this->workspace}: support answered")->lines(preg_split('/\R+/', $this->answer))->action('Open your requests', url('/help'));
    }
}

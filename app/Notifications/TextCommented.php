<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Str;

class TextCommented extends Message
{
    public function __construct(private string $workspace, private string $from, private string $title, private string $text, private int $item) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail("{$this->workspace}: a comment on “".Str::limit($this->title, 60).'”')->line("{$this->from} wrote:")
            ->line(Str::limit($this->text, 600))->action('Open the text', url("/studio/{$this->item}"));
    }
}

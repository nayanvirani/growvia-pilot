<?php

namespace App\Notifications;

use App\Models\Announcement;
use Illuminate\Notifications\Messages\MailMessage;

class News extends Message
{
    public function __construct(private Announcement $news) {}

    /** Taken down while it waited in line: do not send it any more. */
    public function shouldSend(): bool
    {
        return $this->news->withdrawn_at === null;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $link = $this->news->link;

        return $this->mail($this->news->title)->lines(preg_split('/\R+/', trim($this->news->body)))
            ->action($link ? 'Read more' : 'Open '.config('app.name'), $link ? (str_starts_with($link, '/') ? url($link) : $link) : url('/'));
    }
}

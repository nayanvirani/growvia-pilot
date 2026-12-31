<?php

namespace App\Notifications;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Base for every e-mail. Sent in the background; while all providers rest it waits in line and is tried again. */
abstract class Message extends Notification implements ShouldQueue
{
    use Queueable;

    public int $backoff = 900;

    public int $timeout = 60;

    /** Days or hours a late e-mail is still useful. */
    protected int $usefulHours = 72;

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours($this->usefulHours);
    }

    /** Account e-mails overtake everything else in the queue. */
    protected function urgent(): void
    {
        $this->onQueue('high');
        $this->backoff = 60;
        $this->usefulHours = 2;
    }

    abstract public function toMail(object $notifiable): MailMessage;

    protected function mail(string $subject): MailMessage
    {
        return (new MailMessage)->subject($subject);
    }
}

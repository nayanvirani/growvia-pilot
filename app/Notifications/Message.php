<?php

namespace App\Notifications;

use App\Models\Tenant;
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

    /** The agency's name, logo and support address, for people in its client workspaces. */
    public ?array $brand = null;

    public function brandedFor(Tenant $tenant): static
    {
        $this->brand = $tenant->brand();

        return $this;
    }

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
        $mail = (new MailMessage)->subject($subject);
        if ($this->brand) {
            $mail->from(config('mail.from.address'), $this->brand['name'])->markdown('mail.branded', ['brand' => $this->brand]);
            if (! empty($this->brand['support_email'])) {
                $mail->replyTo($this->brand['support_email']);
            }
        }

        return $mail;
    }
}

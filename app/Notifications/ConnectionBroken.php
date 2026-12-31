<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class ConnectionBroken extends Message
{
    /** @param list<string> $lines */
    public function __construct(private string $workspace, private array $lines, private bool $reconnect, private int $waiting) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail("{$this->workspace}: a connection stopped working")
            ->line('This does not work right now:')->lines(array_map(fn ($l) => "- {$l}", $this->lines))
            ->line($this->reconnect ? 'It takes about 2 minutes to connect again. Nothing is lost.' : 'This has lasted for a day. The app keeps trying. Please check that your shop or account is online.')
            ->lines($this->waiting ? [$this->waiting === 1 ? 'One approved text waits and goes out after that.' : "{$this->waiting} approved texts wait and go out after that."] : [])
            ->action('See your connections', url('/connect'))->line('We write only once about each problem.');
    }
}

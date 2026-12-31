<?php

namespace App\Notifications;

use App\Platform\Providers;
use Illuminate\Notifications\Messages\MailMessage;

class ConnectionEnding extends Message
{
    public function __construct(private string $workspace, private string $text, private string $provider) {}

    public function toMail(object $notifiable): MailMessage
    {
        $name = Providers::name($this->provider);

        return $this->mail("{$this->workspace}: connect {$name} again soon")->line($this->text)
            ->line("{$name} asks for this regularly, for your safety. It takes about 2 minutes, and your planned posts stay as they are.")
            ->action("Connect {$name} again", url("/connect/{$this->provider}"));
    }
}

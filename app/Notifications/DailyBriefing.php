<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class DailyBriefing extends Message
{
    /** @param array{headline: string, todo: list<array{text: string, link: string}>} $brief */
    public function __construct(private string $workspace, private array $brief) {}

    public function toMail(object $notifiable): MailMessage
    {
        $mail = $this->mail("{$this->workspace}: your day")->line($this->brief['headline']);
        if ($this->brief['todo']) {
            $mail->line('**For today**')->lines(array_map(fn ($t) => '- '.$t['text'], $this->brief['todo']));
        }

        return $mail->action('Open the app', url('/'))->line('You can turn this e-mail off under Settings.');
    }
}

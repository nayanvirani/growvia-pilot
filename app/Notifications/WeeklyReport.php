<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class WeeklyReport extends Message
{
    /** @param array{headline: string, next_actions: list<string>} $summary */
    public function __construct(private string $workspace, private array $summary) {}

    public function toMail(object $notifiable): MailMessage
    {
        $mail = $this->mail("{$this->workspace}: your week")->line($this->summary['headline']);
        if ($this->summary['next_actions']) {
            $mail->line('**What to do next**')->lines(array_map(fn ($a) => "- {$a}", $this->summary['next_actions']));
        }

        return $mail->action('Open the report', url('/analytics'))->line('You can turn this e-mail off under Settings.');
    }
}

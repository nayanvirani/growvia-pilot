<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class AgentFinished extends Message
{
    /** @param list<string> $results */
    public function __construct(private string $workspace, private string $title, private array $results, private int $waiting) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail("{$this->workspace}: your AI agent is done")->line("{$this->title}. This is what it made:")->lines(array_map(fn ($r) => "- {$r}", $this->results))
            ->action($this->waiting ? 'Check and approve' : 'Open your workspace', url($this->waiting ? '/approvals' : '/'))->line('Nothing is published and nobody is contacted until you approve it.');
    }
}

<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class ApprovalsWaiting extends Message
{
    /** @param list<string> $titles The ones waiting longest */
    public function __construct(private string $workspace, private int $count, private array $titles) {}

    public function toMail(object $notifiable): MailMessage
    {
        $rest = $this->count - count($this->titles);

        return $this->mail("{$this->workspace}: {$this->count} ".($this->count === 1 ? 'thing waits' : 'things wait').' for your decision')
            ->line('Nothing is published or changed before you approve it:')->lines(array_map(fn ($t) => "- {$t}", $this->titles))->lines($rest > 0 ? ["- and {$rest} more"] : [])
            ->action('Check them', url('/approvals'))->line('You can turn this reminder off under Settings.');
    }
}

<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class TaskAssigned extends Message
{
    public function __construct(private string $workspace, private string $from, private string $title, private ?string $due) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail("{$this->workspace}: a task for you")->line("{$this->from} gave you a task:")->line($this->title)
            ->lines($this->due ? ["Due on {$this->due}."] : [])->action('Open your tasks', url('/tasks?mine=1'));
    }
}

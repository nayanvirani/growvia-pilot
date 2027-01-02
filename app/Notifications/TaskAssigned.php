<?php

namespace App\Notifications;

use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

class TaskAssigned extends Message
{
    public function __construct(private string $workspace, private string $from, private string $title, private ?string $due) {}

    /** Tells the person who should do it, unless they gave it to themselves. */
    public static function tell(Task $task, User $from, Tenant $tenant): void
    {
        if ($task->user_id && $task->user_id !== $from->id && $task->status === 'open') {
            rescue(fn () => $task->user->notify((new self($tenant->name, $from->name, $task->title, $task->due_on?->format('j M Y')))->brandedFor($tenant)));
        }
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail("{$this->workspace}: a task for you")->line("{$this->from} gave you a task:")->line($this->title)
            ->lines($this->due ? ["Due on {$this->due}."] : [])->action('Open your tasks', url('/tasks?mine=1'));
    }
}

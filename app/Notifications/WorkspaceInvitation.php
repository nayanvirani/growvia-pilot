<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class WorkspaceInvitation extends Message
{
    public function __construct(private string $workspace, private string $role, private string $url) {}

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail("Join {$this->workspace}")->line("You are invited to work in {$this->workspace} as {$this->role}.")->action('Accept the invitation', $this->url)->line('The link works for 7 days.');
    }
}

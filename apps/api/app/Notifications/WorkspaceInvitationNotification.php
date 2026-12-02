<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WorkspaceInvitationNotification extends Notification
{
    public function __construct(public string $workspace, public string $role, public string $token, public string $email) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // Fragment, not query: the token must not reach proxy access logs.
        $url = config('app.frontend_url').'/accept-invite#'.http_build_query(['token' => $this->token, 'email' => $this->email]);

        return (new MailMessage)
            ->subject("You're invited to {$this->workspace} on stillup")
            ->line("You've been invited to join {$this->workspace} as {$this->role}.")
            ->action('Accept invitation', $url)
            ->line('This invitation expires in 7 days. If you did not expect it, ignore this email.');
    }
}

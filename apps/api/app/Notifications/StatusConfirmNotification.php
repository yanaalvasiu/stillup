<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StatusConfirmNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $workspace, public string $token) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // Fragment, not query: the token must not reach proxy access logs.
        return (new MailMessage)
            ->subject("Confirm status updates for {$this->workspace}")
            ->line("Confirm to get an email when a service of {$this->workspace} has an outage and when it is resolved.")
            ->action('Confirm subscription', config('app.frontend_url').'/status-subscription#'.http_build_query(['action' => 'confirm', 'token' => $this->token]))
            ->line('If you did not ask for this, ignore this email and nothing will be sent to you.');
    }
}

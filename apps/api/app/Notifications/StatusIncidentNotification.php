<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Public information only: the same title the status page shows. */
class StatusIncidentNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $title, public bool $resolved, public string $unsubscribeToken)
    {
        $this->afterCommit = true; // never mail about an incident that rolled back
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->resolved ? "Resolved: {$this->title}" : "Outage: {$this->title}")
            ->line($this->resolved ? "{$this->title} is resolved." : "We are investigating: {$this->title}.")
            ->action('Unsubscribe', config('app.frontend_url').'/status-subscription#'.http_build_query(['action' => 'unsubscribe', 'token' => $this->unsubscribeToken]));
    }
}

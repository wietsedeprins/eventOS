<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

final class InvitationNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $organizationName,
        public readonly string $roleName,
        public readonly string $token,
        public readonly Carbon $expiresAt,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = rtrim((string) config('eventos.portal_url'), '/').'/invitations/accept?token='.urlencode($this->token);

        return (new MailMessage)
            ->subject("Uitnodiging voor {$this->organizationName} op EventOS")
            ->line("Je bent uitgenodigd om lid te worden van {$this->organizationName} als {$this->roleName}.")
            ->action('Uitnodiging bekijken', $url)
            ->line('Deze uitnodiging is geldig tot '.$this->expiresAt->toDayDateTimeString().' (UTC).');
    }
}

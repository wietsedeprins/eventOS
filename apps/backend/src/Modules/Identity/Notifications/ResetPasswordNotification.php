<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class ResetPasswordNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly string $token) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = rtrim((string) config('eventos.portal_url'), '/').'/reset-password?'.http_build_query([
            'token' => $this->token,
            'email' => $notifiable->email,
        ]);

        return (new MailMessage)
            ->subject('Wachtwoord opnieuw instellen')
            ->line('Je ontvangt deze e-mail omdat er een wachtwoordherstel is aangevraagd voor je EventOS-account.')
            ->action('Wachtwoord opnieuw instellen', $url)
            ->line('Deze link is '.config('auth.passwords.users.expire').' minuten geldig.')
            ->line('Heb je dit niet aangevraagd? Dan hoef je niets te doen.');
    }
}

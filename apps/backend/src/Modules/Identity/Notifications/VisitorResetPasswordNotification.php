<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Password reset for Visitor App accounts. The link opens the app (deep link); the code is
 * also shown in the mail so it can be typed in when the link does not open the app.
 */
final class VisitorResetPasswordNotification extends Notification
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
        $url = rtrim((string) config('eventos.visitor.app_link'), '/').'/reset-password?'.http_build_query([
            'token' => $this->token,
            'email' => $notifiable->email,
        ]);

        return (new MailMessage)
            ->subject('Wachtwoord opnieuw instellen')
            ->line('Je ontvangt deze e-mail omdat er een wachtwoordherstel is aangevraagd voor je EventOS-account.')
            ->action('Wachtwoord opnieuw instellen in de app', $url)
            ->line('Opent de link de app niet? Vul dan deze herstelcode in de app in:')
            ->line($this->token)
            ->line('De code is '.config('auth.passwords.visitors.expire').' minuten geldig. Heb je dit niet aangevraagd? Dan hoef je niets te doen.');
    }
}

<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Notifications;

use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Modules\Tenancy\Support\BrandedMail;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/** Invitation to join an organization, in that organization's brand. */
final class InvitationNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $organizationName,
        public readonly string $roleName,
        public readonly string $token,
        public readonly Carbon $expiresAt,
        public readonly ?Branding $branding = null,
        public readonly bool $whiteLabel = false,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = rtrim((string) config('eventos.portal_url'), '/').'/invitations/accept?token='.urlencode($this->token);

        return BrandedMail::make(
            $this->branding,
            $this->whiteLabel,
            $this->organizationName,
            "Uitnodiging voor {$this->organizationName} op EventOS",
            ["Je bent uitgenodigd om lid te worden van {$this->organizationName} als {$this->roleName}."],
            'Uitnodiging bekijken',
            $url,
            ['Deze uitnodiging is geldig tot '.$this->expiresAt->toDayDateTimeString().' (UTC).'],
        );
    }
}

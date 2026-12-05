<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Support;

use EventOS\Modules\Tenancy\Models\Branding;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * E-mail in the customer's brand (docs/WHITE-LABEL.md §5). The sending address always stays the
 * platform's own (SPF/DKIM/DMARC; no spoofing of customer domains): only the display name,
 * reply-to, logo, colour and footer follow the brand. Sender name, reply-to and footer need the
 * white_label module; logo and colour are part of every plan, as in the portal.
 */
final class BrandedMail
{
    /**
     * @param  list<string>  $lines
     * @param  list<string>  $outro
     */
    public static function make(
        ?Branding $branding,
        bool $whiteLabel,
        string $fallbackName,
        string $subject,
        array $lines,
        ?string $actionText = null,
        ?string $actionUrl = null,
        array $outro = [],
    ): MailMessage {
        $brand = Branding::present($branding);
        $name = $brand['display_name'] ?? $fallbackName;
        $senderName = $whiteLabel && $branding?->email_sender_name ? $branding->email_sender_name : null;

        $message = (new MailMessage)
            ->subject($subject)
            ->view(['html' => 'mail.branded', 'text' => 'mail.branded-text'], [
                'brandName' => $name,
                'logoUrl' => $brand['logo_url'],
                'primaryColor' => $brand['primary_color'],
                'lines' => $lines,
                'actionText' => $actionText,
                'actionUrl' => $actionUrl,
                'outro' => $outro,
                'footer' => $whiteLabel ? $branding?->email_footer : null,
                'poweredBy' => config('app.name', 'EventOS'),
            ]);

        if ($senderName !== null) {
            $message->from((string) config('mail.from.address'), $senderName);
        }
        if ($whiteLabel && $branding?->email_reply_to) {
            $message->replyTo($branding->email_reply_to, $senderName ?? $name);
        }

        return $message;
    }
}

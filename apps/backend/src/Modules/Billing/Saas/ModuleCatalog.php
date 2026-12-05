<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Saas;

use EventOS\Shared\Saas\Entitlements;

/**
 * The sellable modules. Organization, team, events and basic branding (logo, colours) are the
 * core and always included. The keys are stable: they are stored on plans and overrides.
 */
final class ModuleCatalog
{
    /** @return array<string, array{name: string, description: string}> */
    public static function all(): array
    {
        return [
            Entitlements::MODULE_POS => ['name' => 'Kassa (POS)', 'description' => 'Producten, verkooppunten, terminals en verkopen.'],
            Entitlements::MODULE_CASHLESS => ['name' => 'Cashless wallets', 'description' => 'Wallets, opwaarderen, terugbetalingen en walletbeheer.'],
            Entitlements::MODULE_OFFLINE => ['name' => 'Offline betalen', 'description' => 'Local Servers, toestellen en offline beleid.'],
            Entitlements::MODULE_EXPERIENCE => ['name' => 'Event experience', 'description' => 'Programma, artiesten, info, FAQ en nieuws in de app.'],
            Entitlements::MODULE_PUSH => ['name' => 'Pushmeldingen', 'description' => 'Pushmeldingen naar bezoekers.'],
            Entitlements::MODULE_WHITE_LABEL => ['name' => 'White-label', 'description' => 'Eigen domeinen, typografie, welkomstscherm, app-icoon en e-mailbranding.'],
            Entitlements::MODULE_BRANDED_APP => ['name' => 'Eigen app', 'description' => 'Een eigen bezoekersapp in de App Store en Google Play.'],
        ];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /** @return array<string, array{name: string, description: string}> */
    public static function limits(): array
    {
        return [
            Entitlements::LIMIT_MEMBERS => ['name' => 'Teamleden', 'description' => 'Leden en openstaande uitnodigingen.'],
            Entitlements::LIMIT_EVENTS => ['name' => 'Evenementen', 'description' => 'Evenementen die niet gearchiveerd of geannuleerd zijn.'],
            Entitlements::LIMIT_TERMINALS => ['name' => 'Terminals', 'description' => 'Actieve kassaterminals over alle evenementen.'],
        ];
    }

    /** @return list<string> */
    public static function limitKeys(): array
    {
        return array_keys(self::limits());
    }
}

<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Enums;

enum PointOfSaleType: string
{
    case Bar = 'bar';
    case Food = 'food';
    case Cashier = 'cashier';
    case Merch = 'merch';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Bar => 'Bar',
            self::Food => 'Foodstand',
            self::Cashier => 'Kassa',
            self::Merch => 'Merchandise',
            self::Other => 'Andere',
        };
    }
}

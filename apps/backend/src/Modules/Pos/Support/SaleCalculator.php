<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Support;

use EventOS\Shared\Exceptions\DomainRuleViolation;

/**
 * Money arithmetic of a receipt, in integer cents.
 *
 * Prices include VAT. Per line: total = quantity × unit_price; VAT = total × rate / (100 + rate),
 * rounded half-to-even to the cent. Deposits (statiegeld) carry no VAT and are booked on 2200.
 */
final class SaleCalculator
{
    /**
     * @param  list<array{description: string, quantity: int, unit_price: int, vat_rate: string|int, deposit?: int}>  $lines
     * @return array{lines: list<array{description: string, quantity: int, unit_price: int, vat_rate: string, deposit: int, line_total: int, vat_amount: int}>, amount: int, net: int, vat: int, deposit: int}
     */
    public static function compute(array $lines): array
    {
        $out = [];
        $net = $vat = $deposit = 0;
        foreach ($lines as $line) {
            $quantity = (int) $line['quantity'];
            $rate = (string) $line['vat_rate'];
            $unitDeposit = (int) ($line['deposit'] ?? 0);
            $total = $quantity * (int) $line['unit_price'];
            $lineVat = self::vatFor($total, $rate);

            $out[] = [
                'description' => (string) $line['description'],
                'quantity' => $quantity,
                'unit_price' => (int) $line['unit_price'],
                'vat_rate' => $rate,
                'deposit' => $unitDeposit,
                'line_total' => $total + $quantity * $unitDeposit,
                'vat_amount' => $lineVat,
            ];
            $net += $total - $lineVat;
            $vat += $lineVat;
            $deposit += $quantity * $unitDeposit;
        }

        $amount = $net + $vat + $deposit;
        if ($amount <= 0) {
            throw new DomainRuleViolation('empty_sale', 'Een verkoop moet een positief bedrag hebben.', 422);
        }

        return ['lines' => $out, 'amount' => $amount, 'net' => $net, 'vat' => $vat, 'deposit' => $deposit];
    }

    /** VAT contained in a VAT-inclusive amount. */
    public static function vatFor(int $grossExclDeposit, string $rate): int
    {
        return self::roundHalfEven($grossExclDeposit * (int) $rate, 100 + (int) $rate);
    }

    /**
     * VAT of the first $units units of a line, such that the whole line always adds up to the
     * VAT stored on it. A refund of units k..m takes vatOfUnits(m) - vatOfUnits(k).
     */
    public static function vatOfUnits(int $units, int $quantity, int $unitPrice, string $rate, int $lineVat): int
    {
        return $units >= $quantity ? $lineVat : self::vatFor($units * $unitPrice, $rate);
    }

    /** Integer division numerator/denominator rounded half to even (banker's rounding). */
    public static function roundHalfEven(int $numerator, int $denominator): int
    {
        $quotient = intdiv($numerator, $denominator);
        $remainder = $numerator - $quotient * $denominator;
        $twice = 2 * $remainder;

        if ($twice > $denominator || ($twice === $denominator && $quotient % 2 !== 0)) {
            $quotient++;
        }

        return $quotient;
    }
}

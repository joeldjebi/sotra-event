<?php

namespace App\Data;

use App\Models\BoardingPoint;

/**
 * Montants d'une commande à une ou plusieurs lignes, en FCFA entiers : somme des lignes (RG-11 à RG-16).
 */
final readonly class OrderQuote
{
    /**
     * @param  list<array{line: OrderLine, point: BoardingPoint, quote: Quote}>  $lines
     */
    public function __construct(public array $lines, public string $feeRate, public string $commissionRate) {}

    public function quantity(): int
    {
        return array_sum(array_map(fn (array $line): int => $line['quote']->quantity, $this->lines));
    }

    public function subtotal(): int
    {
        return array_sum(array_map(fn (array $line): int => $line['quote']->subtotal(), $this->lines));
    }

    public function fee(): int
    {
        return array_sum(array_map(fn (array $line): int => $line['quote']->fee(), $this->lines));
    }

    public function commission(): int
    {
        return array_sum(array_map(fn (array $line): int => $line['quote']->commission(), $this->lines));
    }

    public function companyAmount(): int
    {
        return array_sum(array_map(fn (array $line): int => $line['quote']->companyAmount(), $this->lines));
    }

    public function total(): int
    {
        return $this->subtotal() + $this->fee();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'quantity' => $this->quantity(),
            // Prix unitaire de la première ligne (ancien format à une ligne) : préférer `items`.
            'unit_price' => $this->lines[0]['quote']->unitPrice ?? 0,
            'subtotal' => $this->subtotal(),
            'fee_rate' => $this->feeRate,
            'fee_amount' => $this->fee(),
            'total' => $this->total(),
            'items' => array_map(fn (array $line): array => [
                'boarding_point_id' => $line['point']->id,
                'boarding_point' => $line['point']->commune.' · '.$line['point']->place,
                'boarding_stop_id' => $line['line']->boardingStopId,
                'offer' => $line['line']->offer->value,
                'offer_label' => $line['line']->offer->label(),
                'pass_type' => $line['line']->type->value,
                'pass_type_label' => $line['line']->type->label(),
                'quantity' => $line['quote']->quantity,
                'unit_price' => $line['quote']->unitPrice,
                'subtotal' => $line['quote']->subtotal(),
                'fee_amount' => $line['quote']->fee(),
                'total' => $line['quote']->total(),
            ], $this->lines),
        ];
    }
}

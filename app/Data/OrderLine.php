<?php

namespace App\Data;

use App\Enums\Offer;
use App\Enums\PassType;

/**
 * Ligne demandée dans une commande : point de montée (et arrêt facultatif), offre, type de Pass et quantité.
 */
final readonly class OrderLine
{
    public function __construct(
        public int $boardingPointId,
        public Offer $offer,
        public PassType $type,
        public int $quantity,
        public ?int $boardingStopId = null,
    ) {}

    /**
     * Deux lignes identiques (même point, arrêt, offre et type) n'en font qu'une.
     */
    public function key(): string
    {
        return implode('|', [$this->boardingPointId, $this->boardingStopId ?? '-', $this->offer->value, $this->type->value]);
    }

    public function withQuantity(int $quantity): self
    {
        return new self($this->boardingPointId, $this->offer, $this->type, $quantity, $this->boardingStopId);
    }

    /**
     * @param  array<string, mixed>  $input  `boarding_point_id`, `offer`, `pass_type`, `quantity`, `boarding_stop_id`
     */
    public static function fromArray(array $input): self
    {
        return new self(
            (int) $input['boarding_point_id'],
            Offer::from((string) $input['offer']),
            PassType::from((string) $input['pass_type']),
            (int) $input['quantity'],
            isset($input['boarding_stop_id']) && $input['boarding_stop_id'] !== '' ? (int) $input['boarding_stop_id'] : null,
        );
    }

    /**
     * Regroupe les lignes identiques en additionnant leurs quantités, dans l'ordre de la première apparition.
     *
     * @param  list<self>  $lines
     * @return list<self>
     */
    public static function merge(array $lines): array
    {
        $merged = [];

        foreach ($lines as $line) {
            $key = $line->key();
            $merged[$key] = isset($merged[$key]) ? $merged[$key]->withQuantity($merged[$key]->quantity + $line->quantity) : $line;
        }

        return array_values($merged);
    }
}

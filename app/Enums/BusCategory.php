<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/**
 * Gamme du véhicule : l'offre qu'il peut assurer. Premium et Gold circulent dans des bus dédiés (RG-09).
 */
enum BusCategory: string
{
    use HasOptions;

    case Standard = 'standard';
    case Premium = 'premium';
    case Gold = 'gold';

    /**
     * Même nom que l'offre correspondante, tel que réglé par l'admin (Offres).
     */
    public function label(): string
    {
        return Offer::from($this->value)->label();
    }
}

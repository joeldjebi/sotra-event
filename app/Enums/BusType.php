<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/**
 * Type de véhicule déclaré par la compagnie dans sa flotte.
 */
enum BusType: string
{
    use HasOptions;

    case Minibus = 'minibus';
    case Midibus = 'midibus';
    case Standard = 'standard';
    case Articulated = 'articule';
    case Coach = 'autocar';

    public function label(): string
    {
        return match ($this) {
            self::Minibus => 'Minibus',
            self::Midibus => 'Midibus',
            self::Standard => 'Bus standard',
            self::Articulated => 'Bus articulé',
            self::Coach => 'Autocar',
        };
    }
}

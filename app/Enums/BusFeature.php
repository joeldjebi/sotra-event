<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/**
 * Équipements d'un bus, cochés par la compagnie dans sa flotte.
 */
enum BusFeature: string
{
    use HasOptions;

    case AirConditioning = 'climatisation';
    case Accessible = 'pmr';
    case Wifi = 'wifi';
    case Usb = 'usb';
    case Toilets = 'toilettes';

    public function label(): string
    {
        return match ($this) {
            self::AirConditioning => 'Climatisation',
            self::Accessible => 'Accès PMR',
            self::Wifi => 'Wi-Fi',
            self::Usb => 'Prises USB',
            self::Toilets => 'Toilettes',
        };
    }
}

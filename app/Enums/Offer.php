<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;
use App\Models\OfferSetting;

/**
 * Offres de Pass (RG-01, RG-09). Les codes sont fixes ; le nom affiché, la description, l'ordre et l'activation
 * sont réglés par l'admin (Offres, table offer_settings), avec les valeurs ci-dessous par défaut.
 */
enum Offer: string
{
    use HasOptions;

    case Standard = 'standard';
    case Premium = 'premium';
    case Gold = 'gold';

    public function label(): string
    {
        return OfferSetting::byCode()[$this->value]['name'] ?? $this->defaultLabel();
    }

    public function tagline(): string
    {
        return OfferSetting::byCode()[$this->value]['description'] ?? $this->defaultTagline();
    }

    public function isActive(): bool
    {
        return OfferSetting::byCode()[$this->value]['is_active'] ?? true;
    }

    public function defaultLabel(): string
    {
        return match ($this) {
            self::Standard => 'Standard',
            self::Premium => 'Premium',
            self::Gold => 'Gold',
        };
    }

    public function defaultTagline(): string
    {
        return match ($this) {
            self::Standard => 'Trajet direct, sans correspondance',
            self::Premium => 'Plus de confort à bord',
            self::Gold => 'Haut de gamme, places réservées',
        };
    }

    /**
     * Toutes les offres dans l'ordre d'affichage réglé par l'admin.
     *
     * @return list<self>
     */
    public static function ordered(): array
    {
        $settings = OfferSetting::byCode();
        $offers = self::cases();
        usort($offers, fn (self $a, self $b): int => [$settings[$a->value]['position'] ?? 99, array_search($a, self::cases(), true)]
            <=> [$settings[$b->value]['position'] ?? 99, array_search($b, self::cases(), true)]);

        return $offers;
    }

    /**
     * Offres proposées pour un nouvel événement (actives), dans l'ordre d'affichage.
     *
     * @return list<self>
     */
    public static function available(): array
    {
        return array_values(array_filter(self::ordered(), fn (self $offer): bool => $offer->isActive()));
    }
}

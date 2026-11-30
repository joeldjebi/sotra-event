<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/**
 * Moyens de paiement (SP-10, PA-01). Les moyens proposés dépendent du pilote de paiement (PaymentGateway::methods) :
 * avec FineoPay, le spectateur choisit son opérateur sur la page de paiement hébergée.
 */
enum PaymentMethod: string
{
    use HasOptions;

    case OrangeMoney = 'orange_money';
    case MtnMomo = 'mtn_momo';
    case MoovMoney = 'moov_money';
    case Wave = 'wave';
    case Card = 'carte';
    case FineoPay = 'fineopay';

    public function label(): string
    {
        return match ($this) {
            self::OrangeMoney => 'Orange Money',
            self::MtnMomo => 'MTN MoMo',
            self::MoovMoney => 'Moov Money',
            self::Wave => 'Wave',
            self::Card => 'Carte bancaire',
            self::FineoPay => 'Mobile Money ou carte',
        };
    }

    /**
     * Le spectateur saisit son numéro Mobile Money dans l'application (msisdn).
     */
    public function isMobileMoney(): bool
    {
        return in_array($this, [self::OrangeMoney, self::MtnMomo, self::MoovMoney, self::Wave], true);
    }

    /**
     * Famille du moyen : `mobile_money` (numéro saisi), `card` (3-D Secure) ou `checkout` (page de paiement hébergée
     * où le spectateur choisit son opérateur).
     */
    public function kind(): string
    {
        return match ($this) {
            self::Card => 'card',
            self::FineoPay => 'checkout',
            default => 'mobile_money',
        };
    }
}

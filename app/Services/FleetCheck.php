<?php

namespace App\Services;

use App\Enums\BusStatus;
use App\Enums\Offer;
use App\Models\Bus;
use App\Models\Company;

/**
 * Cohérence entre la capacité demandée pour une offre (bus × places) et la flotte déclarée par la compagnie :
 * bus de la gamme de l'offre, en service ou en réserve. Simple avertissement, jamais bloquant.
 */
class FleetCheck
{
    /**
     * @return array{buses: int, max_seats: int} bus disponibles de la gamme et places du plus grand
     */
    public function available(Company $company, Offer $offer): array
    {
        $row = Bus::query()->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('category', $offer->value)
            ->whereIn('status', [BusStatus::InService, BusStatus::Reserve])
            ->selectRaw('count(*) as buses, coalesce(max(capacity), 0) as max_seats')
            ->first();

        return ['buses' => (int) $row?->getAttribute('buses'), 'max_seats' => (int) $row?->getAttribute('max_seats')];
    }

    /**
     * Avertissements pour une capacité saisie ; vide quand la flotte suffit ou que rien n'est saisi.
     *
     * @return list<string>
     */
    public function warnings(Company $company, Offer $offer, ?int $busCount, ?int $seatsPerBus): array
    {
        if ($busCount === null || $busCount <= 0) {
            return [];
        }

        if (! Bus::query()->withoutGlobalScopes()->where('company_id', $company->id)->exists()) {
            return ["{$company->name} n'a pas encore saisi sa flotte : le nombre de bus ne peut pas être vérifié."];
        }

        $fleet = $this->available($company, $offer);

        if ($fleet['buses'] === 0) {
            return ["Aucun bus {$offer->label()} en service ou en réserve dans la flotte de {$company->name}."];
        }

        $warnings = [];

        if ($busCount > $fleet['buses']) {
            $warnings[] = "{$busCount} bus demandés, mais la flotte de {$company->name} n'en compte que {$fleet['buses']} en {$offer->label()} (en service ou en réserve).";
        }

        if ($seatsPerBus !== null && $seatsPerBus > $fleet['max_seats']) {
            $warnings[] = "{$seatsPerBus} places par bus, mais les bus {$offer->label()} de la flotte en ont {$fleet['max_seats']} au plus.";
        }

        return $warnings;
    }
}

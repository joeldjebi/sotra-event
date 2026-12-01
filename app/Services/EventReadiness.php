<?php

namespace App\Services;

use App\Enums\DropZoneUsage;
use App\Enums\EventStatus;
use App\Enums\Offer;
use App\Enums\PassType;
use App\Models\Event;

/**
 * Liste de contrôle d'un événement : ce qui manque pour le proposer à la compagnie puis ouvrir la vente
 * (AD-05, AD-06).
 */
class EventReadiness
{
    public function __construct(private readonly CompanyDefaultLines $defaultLines) {}

    /**
     * @return array<string, array{label: string, ok: bool, problems: list<string>, notes: list<string>}>
     */
    public function checks(Event $event): array
    {
        $event->loadMissing(['offers', 'boardingPoints', 'prices', 'dropZones', 'company']);
        $automatic = $this->defaultLines->acceptsAutomatically($event);

        return [
            'informations' => $this->section('Informations', $this->informationProblems($event)),
            'points' => $this->section('Points d\'embarquement', $this->pointProblems($event)),
            'pricing' => $this->section('Grille tarifaire', $this->pricingProblems($event)),
            'publication' => $this->section('Canaux & publication', $this->publicationProblems($event)),
            'acceptance' => $this->section('Acceptation par la compagnie', $automatic || in_array($event->status, [EventStatus::Accepted, EventStatus::OnSale], true)
                ? [] : ['La compagnie n\'a pas encore accepté l\'événement.']),
            'capacity' => $this->section('Bus et places par offre (facultatif)', [], $this->capacityNotes($event, $automatic)),
        ];
    }

    /**
     * Proposition possible : informations, points et grille complets (la compagnie juge sur cette base).
     */
    public function canPropose(Event $event): bool
    {
        if (! in_array($event->status, [EventStatus::Draft, EventStatus::Negotiating], true)) {
            return false;
        }

        $checks = $this->checks($event);

        return $checks['informations']['ok'] && $checks['points']['ok'] && $checks['pricing']['ok'];
    }

    /**
     * Ouverture de la vente (AD-05) : les 4 premiers onglets complets et l'événement accepté. Bus et places par offre
     * restent facultatifs : sans eux, la vente n'a pas de limite de places ; ils se fixent en général vers J-2.
     */
    public function canOpenSale(Event $event): bool
    {
        if ($event->status !== EventStatus::Accepted) {
            return false;
        }

        foreach ($this->checks($event) as $check) {
            if (! $check['ok']) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $problems  ce qui bloque
     * @param  list<string>  $notes  informations non bloquantes
     * @return array{label: string, ok: bool, problems: list<string>, notes: list<string>}
     */
    private function section(string $label, array $problems, array $notes = []): array
    {
        return ['label' => $label, 'ok' => $problems === [], 'problems' => $problems, 'notes' => $notes];
    }

    /**
     * @return list<string>
     */
    private function informationProblems(Event $event): array
    {
        $problems = [];

        if ($event->transport_lead_id === null) {
            $problems[] = 'Le promoteur n\'a pas de chef de projet transport : il doit en créer un dans « Mon équipe », puis enregistrez l\'étape 1.';
        }

        if ($event->ends_at->lte($event->starts_at)) {
            $problems[] = 'La fin prévue doit être après le début de l\'événement.';
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function pointProblems(Event $event): array
    {
        if ($event->boardingPoints->isEmpty()) {
            return ['Ajoutez au moins un point d\'embarquement.'];
        }

        $problems = [];

        foreach ($event->boardingPoints as $point) {
            if ($point->return_departure_at->lt($event->ends_at)) {
                $problems[] = "{$point->commune} · {$point->place} : le départ retour doit être après la fin prévue de l'événement (AD-06).";
            }

            if ($point->departure_at->gte($event->starts_at)) {
                $problems[] = "{$point->commune} · {$point->place} : le départ aller doit précéder le début de l'événement.";
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function pricingProblems(Event $event): array
    {
        $offers = $event->activeOffers();

        if ($offers === []) {
            return ['Activez au moins une offre (Standard, Premium ou Gold).'];
        }

        $problems = [];

        foreach ($event->usedZones() as $zone) {
            foreach ($offers as $offer) {
                $hasRoundTrip = $event->prices->contains(fn ($price) => $price->zone === $zone
                    && $price->offer === $offer && $price->pass_type === PassType::RoundTrip);

                if (! $hasRoundTrip) {
                    $problems[] = "Zone {$zone} · {$offer->label()} : prix aller-retour manquant (AD-06).";
                }
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function publicationProblems(Event $event): array
    {
        $problems = [];

        if ($event->channels === []) {
            $problems[] = 'Activez au moins un canal de vente.';
        }

        foreach ([DropZoneUsage::DropOff, DropZoneUsage::PickUp] as $usage) {
            if (! $event->dropZones->contains(fn ($zone) => $zone->usage === $usage)) {
                $problems[] = "Définissez une zone « {$usage->label()} ».";
            }
        }

        return $problems;
    }

    /**
     * Offres sans capacité : vendues sans limite de places tant que bus et places ne sont pas fixés.
     *
     * @return list<string>
     */
    private function capacityNotes(Event $event, bool $automatic): array
    {
        $notes = [];

        foreach ($event->offers->sortBy(fn ($offer) => array_search($offer->offer, Offer::ordered(), true)) as $offer) {
            if ($offer->capacity() !== null) {
                continue;
            }

            $notes[] = $automatic && $this->defaultLines->capacityFor($event, $offer->offer) !== null
                ? "{$offer->offer->label()} : sera reprise des lignes de la compagnie à l'ouverture de la vente."
                : "{$offer->offer->label()} : non fixée, vente sans limite de places (à fixer vers J-2).";
        }

        return $notes;
    }
}

<?php

namespace App\Support;

use App\Enums\Offer;
use App\Enums\PassType;
use App\Models\Event;
use App\Models\Pass;
use Illuminate\Support\Collection;

/**
 * Regroupe une liste de Pass par événement, puis par offre et type de trajet (« Standard · Aller-retour »), quels que
 * soient la commande et le moment de l'achat : affichage en accordéon dans l'app et sur le site.
 *
 * Événements : le plus proche d'abord (à venir) ou le plus récent d'abord (historique) ; groupes dans l'ordre des
 * offres (Standard, Premium, Gold…) puis des types (aller-retour, aller simple, retour simple) ; Pass dans l'ordre reçu.
 */
class PassGroups
{
    /**
     * @param  Collection<int, Pass>  $passes
     * @return list<array{event: Event, count: int, groups: list<array{offer: Offer, type: PassType, label: string, passes: Collection<int, Pass>}>}>
     */
    public static function byEvent(Collection $passes, bool $soonestFirst = true): array
    {
        $offerRank = array_flip(array_map(fn (Offer $offer): string => $offer->value, Offer::ordered()));
        $typeRank = array_flip(array_map(fn (PassType $type): string => $type->value, PassType::cases()));

        return $passes
            ->groupBy('event_id')
            ->map(function (Collection $eventPasses) use ($offerRank, $typeRank): array {
                /** @var Pass $first */
                $first = $eventPasses->first();

                $groups = $eventPasses
                    ->groupBy(fn (Pass $pass): string => $pass->offer->value.'|'.$pass->pass_type->value)
                    ->map(fn (Collection $groupPasses): array => [
                        'offer' => $groupPasses->first()->offer,
                        'type' => $groupPasses->first()->pass_type,
                        'label' => $groupPasses->first()->offer->label().' · '.$groupPasses->first()->pass_type->label(),
                        'passes' => $groupPasses->values(),
                    ])
                    ->sortBy(fn (array $group): array => [$offerRank[$group['offer']->value] ?? 99, $typeRank[$group['type']->value]])
                    ->values()
                    ->all();

                return ['event' => $first->event, 'count' => $eventPasses->count(), 'groups' => $groups];
            })
            ->sortBy(fn (array $group): int => $group['event']->starts_at->getTimestamp(), SORT_REGULAR, ! $soonestFirst)
            ->values()
            ->all();
    }
}

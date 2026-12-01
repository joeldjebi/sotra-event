<?php

namespace App\Enums;

/**
 * Étapes d'une mission signalées par le convoyeur, chacune notifiée aux passagers concernés.
 *
 * Aller : dépôt → point d'embarquement → départ → arrivée au lieu. Retour : en route vers la zone de reprise →
 * arrivée à la zone (embarquement) → départ → arrivée dans la commune.
 */
enum MissionStep: string
{
    case LeftDepot = 'depart_depot';
    case AtStop = 'au_point';
    case Departed = 'depart';
    case Arrived = 'arrivee';
    /** Passagers non montés au départ du bus. */
    case Missed = 'manque';

    public function label(Direction $direction): string
    {
        return match ($this) {
            self::LeftDepot => $direction === Direction::Outbound ? 'Bus parti du dépôt' : 'Bus en route vers la zone de reprise',
            self::AtStop => $direction === Direction::Outbound ? 'Bus au point d\'embarquement' : 'Bus à la zone de reprise',
            self::Departed => 'Départ du bus',
            self::Arrived => $direction === Direction::Outbound ? 'Arrivée au lieu de l\'événement' : 'Arrivée dans la commune',
            self::Missed => 'Bus parti sans vous',
        };
    }
}

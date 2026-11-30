<?php

namespace App\Support;

/**
 * Écrans de l'espace compagnie que l'admin ACCES TRANS ouvre aussi pour une compagnie
 * (Compagnies › ⋯, route « admin.companies.{nom} ») afin de la rendre opérationnelle.
 */
final class CompanyPages
{
    /** @var array<string, array{0: string, 1: string, 2: string}> nom => [uri, composant Livewire, titre] */
    public const ADMIN_PAGES = [
        'lines' => ['lignes', 'company.default-lines', 'Lignes de bus par défaut'],
        'fleet' => ['flotte', 'company.buses-table', 'Flotte de bus'],
        'depots' => ['depots', 'company.depots-table', 'Dépôts'],
        'staff' => ['personnel', 'company.staff-table', 'Chauffeurs & convoyeurs'],
        'tech-teams' => ['equipes-techniques', 'company.tech-teams-table', 'Équipes service technique'],
        'devices' => ['terminaux', 'company.devices-table', 'PDA & terminaux'],
    ];
}

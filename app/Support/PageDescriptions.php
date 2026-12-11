<?php

namespace App\Support;

/**
 * Description courte affichée sous le titre de chaque page du backoffice (console ACCES TRANS, espace compagnie,
 * espace promoteur) : à quoi sert la page et comment s'en servir. Indexée par nom de route.
 */
final class PageDescriptions
{
    /** @var array<string, string> */
    private const DESCRIPTIONS = [
        // Console ACCES TRANS
        'admin.dashboard' => 'Vue d\'ensemble de l\'activité : ventes et remplissage de la période, événements en préparation et points d\'attention. Filtrez par période et par compagnie.',
        'admin.events' => 'Tous les événements et leur statut. Créez un événement puis configurez-le en 5 onglets : informations, points d\'embarquement, grille tarifaire, publication, puis bus et places (facultatif).',
        'admin.events.create' => 'Renseignez les informations de l\'événement. Les étapes suivantes (points, tarifs, publication) s\'ouvrent après l\'enregistrement.',
        'admin.events.edit' => 'Configurez l\'événement en 5 onglets, le dernier (bus et places) étant facultatif. Le panneau de droite indique ce qui manque, puis permet de le proposer à la compagnie et d\'ouvrir la vente.',
        'admin.events.disruption' => 'Annulez l\'événement ou un départ (remboursement intégral), ou reportez-le à une nouvelle date. Les détenteurs de Pass sont prévenus par SMS et notification.',
        'admin.companies' => 'Les compagnies de transport partenaires : fiche, contrat, compte de reversement et administrateur. Le menu « ⋯ » donne accès à leurs lignes de bus par défaut.',
        'admin.companies.lines' => 'Lieux d\'embarquement habituels de la compagnie dans les 13 communes, avec destination et bus par offre. Une compagnie qui dessert le lieu d\'un événement l\'accepte d\'office.',
        'admin.companies.fleet' => 'Bus de la compagnie : places, gamme, type, équipements, statut et dépôt. Saisis ici ou importés depuis Excel, ils servent à vérifier que les bus demandés pour un événement existent.',
        'admin.promoters' => 'Les organisateurs d\'événements. Examinez les dossiers d\'inscription, puis validez, refusez, suspendez ou réactivez un promoteur.',
        'admin.event-requests' => 'Événements proposés par les promoteurs. Accepter ouvre la création de l\'événement préremplie ; refuser demande un motif.',
        'admin.sales' => 'Ventes d\'un événement, toutes compagnies : indicateurs, offres, canaux, points d\'embarquement et reversement. Export Excel possible.',
        'admin.operations' => 'Suivi en direct le jour J : pannes ouvertes, carte des bus, ponctualité des départs. Consultation seule, les décisions restent aux compagnies.',
        'admin.devices' => 'Terminaux (PDA et smartphones) de toutes les compagnies : état, version de l\'application et dernière synchronisation. Consultation seule.',
        'admin.call-center' => 'Recherchez un spectateur par téléphone ou code de Pass pour voir ses Pass et son bus, renvoyer ou transférer un Pass, l\'annuler ou ouvrir une réclamation.',
        'admin.passes' => 'Recherchez un Pass par code ou téléphone : historique des scans et transferts, réclamations, transfert, annulation et remboursement.',
        'admin.payments' => 'Historique des paiements : chaque tentative (PAY-…, transaction FineoPay, commande, spectateur, montant, statut, motif d\'échec), notifications reçues de FineoPay et vérification à la demande ; transactions du compte FineoPay lues en direct et rapprochées.',
        'admin.refunds' => 'Suivi des remboursements et de leurs délais. Relancez un remboursement automatique ou traitez-le à la main en saisissant la référence de l\'opération.',
        'admin.payouts' => 'Relevés de reversement par événement et par compagnie : recalcul tant qu\'ils ne sont pas validés, validation, paiement et justificatif.',
        'admin.venues' => 'Stades, salles et autres lieux d\'événements. Leur position GPS sert à calculer la zone tarifaire de chaque point d\'embarquement.',
        'admin.categories' => 'Catégories d\'événements (concert, football…). Chaque événement en a une ; les applications s\'en servent comme filtre. Une catégorie utilisée se désactive au lieu d\'être supprimée.',
        'admin.offers' => 'Les trois offres de Pass (Standard, Premium, Gold) : nom affiché, description, ordre et activation. Une offre désactivée n\'est plus proposée pour un nouvel événement ; ceux qui l\'ont déjà la gardent.',
        'admin.users' => 'Comptes de l\'équipe ACCES TRANS et leurs rôles. Un nouveau compte reçoit un lien ou un mot de passe initial, puis active sa double authentification.',
        'admin.mobile-users' => 'Utilisateurs des applications : spectateurs et personnel des compagnies (convoyeurs, techniciens). Consultation seule.',
        'admin.mobile-users.customer' => 'Tout sur un spectateur : profil et sessions, commandes et paiements (réussis et échoués), Pass détenus et leurs montées, Pass offerts, transferts, remboursements, réclamations, avis et messages reçus.',
        'admin.documentation' => 'Guide pas à pas pour créer un événement complet et rendre une compagnie opérationnelle, avec l\'état réel des compagnies et des événements et un lien vers chaque élément manquant.',
        'admin.companies.depots' => 'Dépôts de la compagnie, avec leur position : ils servent à proposer le bus de réserve le plus proche en cas de panne.',
        'admin.companies.staff' => 'Chauffeurs, convoyeurs et techniciens de la compagnie. Convoyeurs et techniciens se connectent aux applications avec le mot de passe initial donné ici.',
        'admin.companies.tech-teams' => 'Équipes du service technique de la compagnie, qui interviennent sur les pannes : techniciens et disponibilité.',
        'admin.companies.devices' => 'PDA et terminaux de la compagnie : inventaire, attribution à un convoyeur et blocage à distance.',
        'admin.audit' => 'Historique des actions faites dans le backoffice : qui a modifié quoi et quand. Consultation seule.',

        // Espace compagnie
        'company.dashboard' => 'Résumé de votre compagnie : personnel, événements proposés à valider et prochains événements.',
        'company.proposed-events' => 'Événements que ACCES TRANS vous propose. Consultez la proposition, acceptez-la ou ouvrez une négociation sur les tarifs ou le volume.',
        'company.events.show' => 'Tout sur l\'événement : informations, carte, offres et capacité, points d\'embarquement, prix, conditions financières, ventes et transport. Acceptez ou négociez une proposition depuis cette page.',
        'company.transport-plan' => 'Tout au même endroit pour un événement : 1. capacité (bus et places par offre), 2. départs générés d\'après les ventes, 3. bus et convoyeur de chaque départ.',
        'company.lines' => 'Vos lieux d\'embarquement habituels dans les 13 communes, avec destination et bus par offre. Vous acceptez d\'office les événements dont vous desservez le lieu.',
        'company.live' => 'Le jour J : compteurs, carte des bus, affectations et positions, actualisés automatiquement.',
        'company.breakdowns' => 'Pannes signalées pendant les événements : alerte, équipe envoyée, étapes de l\'intervention et résultat.',
        'company.sales' => 'Ventes d\'un événement : Pass vendus, recettes, offres, canaux et points d\'embarquement.',
        'company.pricing' => 'Offres et grille tarifaire des événements, en consultation. Pour discuter un prix, passez par « Événements proposés ».',
        'company.demand' => 'D\'où viennent les spectateurs, commune par commune, et si les places prévues au départ de chaque commune suffisent.',
        'company.reports' => 'Documents à télécharger pour chaque événement : ventes (Excel), rapport qualité et relevé de reversement (PDF).',
        'company.payouts' => 'Votre prochain reversement (montant et échéance), l\'estimation des événements en vente, l\'historique et les justificatifs.',
        'company.assignments' => 'Tout au même endroit pour un événement : 1. capacité (bus et places par offre), 2. départs générés d\'après les ventes, 3. bus et convoyeur de chaque départ.',
        'company.conveyors' => 'Une ligne par convoyeur : choisissez son départ aller et son départ retour pour l\'événement. Il voit aussitôt sa mission dans l\'app pro.',
        'company.assignments.fleet' => 'Votre flotte de bus : places, gamme (offre assurée), type de véhicule et équipements. Elle sert aux affectations et à vérifier que les bus demandés pour un événement sont disponibles.',
        'company.depots' => 'Dépôts où stationnent vos bus. Leur position sert à proposer le bus de réserve le plus proche en cas de panne.',
        'company.staff' => 'Chauffeurs, convoyeurs et techniciens. Convoyeurs et techniciens se connectent aux applications avec un mot de passe initial donné ici.',
        'company.tech-teams' => 'Équipes du service technique qui interviennent sur les pannes : techniciens et disponibilité.',
        'company.devices' => 'PDA et terminaux de la compagnie : inventaire, attribution à une personne et blocage à distance.',
        'company.team' => 'Comptes de votre compagnie (administration, directions). Chacun reçoit un mot de passe initial à changer, puis active sa double authentification.',
        'company.quality.overview' => 'Bilan de la qualité de service au lendemain de l\'événement : notes, ponctualité, réclamations.',
        'company.quality.reviews' => 'Notes et commentaires laissés par les spectateurs après leur trajet.',
        'company.quality.complaints' => 'Réclamations des spectateurs. « Traiter » permet de la prendre en charge puis d\'envoyer la réponse par SMS.',
        'company.quality.punctuality' => 'Pour chaque départ : heure prévue, heure réelle et écart, ainsi que les pannes.',
        'company.quality.crews' => 'Notes des chauffeurs et convoyeurs, et leur écart à l\'heure de départ.',
        'company.quality.pilot' => 'Comparaison des événements entre eux sur les indicateurs de qualité.',

        // Espace promoteur
        'promoter.dashboard' => 'Suivi en direct de votre événement : indicateurs, arrivées prévues et réelles par quart d\'heure, retards. Actualisé automatiquement.',
        'promoter.events' => 'Tous vos événements acceptés, passés, en cours et à venir, avec les Pass vendus et le remplissage.',
        'promoter.events.show' => 'Tout sur l\'événement, par onglet : ventes, embarquement, transport, carte en direct, incidents, avis et messages.',
        'promoter.event' => 'Informations de l\'événement, points d\'embarquement et horaires des bus, en consultation.',
        'promoter.drop-zones' => 'Où les bus déposent et reprennent les spectateurs (ex. « Parking P3 · porte Nord »). Modifiables jusqu\'à la fin de l\'événement.',
        'promoter.messages' => 'Envoyez un message aux spectateurs de votre événement et suivez les envois.',
        'promoter.report' => 'Bilan de l\'événement : spectateurs transportés, ponctualité, incidents et note. Export PDF.',
        'promoter.event-requests' => 'Proposez vos événements à ACCES TRANS. Une demande se modifie ou se retire tant qu\'elle est à l\'étude.',
        'promoter.team' => 'Comptes de votre structure (administrateurs, chefs de projet transport). Chacun reçoit un mot de passe initial puis active sa double authentification.',
        'promoter.organisation' => 'Votre dossier auprès de ACCES TRANS : statut et pièces justificatives (RCCM…). Seul l\'administrateur le complète.',
        'promoter.kit' => 'Lien de vente du Pass, QR code et visuels à intégrer dans votre communication, pour chaque événement en vente.',
    ];

    public static function for(?string $routeName): ?string
    {
        return $routeName !== null ? (self::DESCRIPTIONS[$routeName] ?? null) : null;
    }

    /**
     * @return array<string, string>
     */
    public static function all(): array
    {
        return self::DESCRIPTIONS;
    }
}

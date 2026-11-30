<?php

namespace App\Services;

use App\Enums\BusStatus;
use App\Enums\DeviceStatus;
use App\Enums\StaffRole;
use App\Models\Bus;
use App\Models\Company;
use App\Models\CompanyLine;
use App\Models\Depot;
use App\Models\Device;
use App\Models\Staff;
use App\Models\TechTeam;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Ce qu'il faut à une compagnie pour être opérationnelle, élément par élément, avec le lien de la console
 * où l'admin complète ce qui manque.
 */
class CompanyReadiness
{
    /**
     * @return list<array{key: string, label: string, ok: bool, detail: string, url: string, action: string}>
     */
    public function checks(Company $company): array
    {
        $fiche = route('admin.companies', ['q' => $company->name]);
        $page = fn (string $name): string => route("admin.companies.{$name}", ['companyId' => $company->id]);

        $admins = $this->count(User::query(), $company, fn (Builder $query) => $query->where('is_active', true));
        $lines = $this->count(CompanyLine::query(), $company);
        $depots = $this->count(Depot::query(), $company);
        $buses = $this->count(Bus::query(), $company, fn (Builder $query) => $query->whereIn('status', [BusStatus::InService, BusStatus::Reserve]));
        $drivers = $this->count(Staff::query(), $company, fn (Builder $query) => $query->where('role', StaffRole::Driver)->where('is_active', true));
        $conveyors = $this->count(Staff::query(), $company, fn (Builder $query) => $query->where('role', StaffRole::Conveyor)->where('is_active', true));
        $teams = $this->count(TechTeam::query(), $company);
        $devices = $this->count(Device::query(), $company, fn (Builder $query) => $query->where('status', DeviceStatus::Active));
        $contractComplete = filled($company->contract_reference) && $company->payout_method !== null && filled($company->payout_details);

        return [
            $this->check('fiche', 'Fiche, contrat et compte de reversement', $contractComplete,
                $contractComplete ? 'Contrat et compte de reversement renseignés.' : 'Référence du contrat ou compte de reversement manquant.', $fiche, 'Modifier la compagnie'),
            $this->check('admin', 'Compte administrateur de la compagnie', $admins > 0,
                $admins > 0 ? "{$admins} compte(s) actif(s)." : 'Aucun compte : la compagnie ne peut pas se connecter.', $fiche, 'Créer l\'administrateur (menu ⋯)'),
            $this->check('lines', 'Lignes de bus par défaut', $lines > 0,
                $lines > 0 ? "{$lines} ligne(s) dans les communes." : 'Aucune ligne : les événements ne sont pas acceptés d\'office ni les points repris.', $page('lines'), 'Gérer les lignes'),
            $this->check('seats', 'Places par bus de chaque offre', $company->seats_per_bus !== null,
                $company->seats_per_bus !== null ? 'Places par bus enregistrées.' : 'Non enregistrées : '.Company::DEFAULT_SEATS_PER_BUS.' places par bus par défaut.', $page('lines'), 'Régler les places'),
            $this->check('depots', 'Dépôts', $depots > 0,
                $depots > 0 ? "{$depots} dépôt(s)." : 'Aucun dépôt : pas de bus de réserve proposé en cas de panne.', $page('depots'), 'Ajouter un dépôt'),
            $this->check('fleet', 'Flotte de bus', $buses > 0,
                $buses > 0 ? "{$buses} bus en service ou en réserve." : 'Aucun bus : les affectations et le contrôle de la flotte sont impossibles.', $page('fleet'), 'Renseigner la flotte'),
            $this->check('staff', 'Chauffeurs et convoyeurs', $drivers > 0 && $conveyors > 0,
                "{$drivers} chauffeur(s), {$conveyors} convoyeur(s) actifs.", $page('staff'), 'Gérer le personnel'),
            $this->check('tech-teams', 'Équipes du service technique', $teams > 0,
                $teams > 0 ? "{$teams} équipe(s)." : 'Aucune équipe : les pannes ne peuvent pas être prises en charge.', $page('tech-teams'), 'Créer une équipe'),
            $this->check('devices', 'PDA et terminaux', $devices > 0,
                $devices > 0 ? "{$devices} terminal(aux) actif(s)." : 'Aucun terminal : les convoyeurs ne peuvent pas scanner les Pass.', $page('devices'), 'Enregistrer un terminal'),
        ];
    }

    public function isOperational(Company $company): bool
    {
        return collect($this->checks($company))->every(fn (array $check): bool => $check['ok']);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  (callable(Builder<TModel>): mixed)|null  $constraint
     */
    private function count(Builder $query, Company $company, ?callable $constraint = null): int
    {
        $query->withoutGlobalScopes()->where('company_id', $company->id);

        if ($constraint !== null) {
            $constraint($query);
        }

        return $query->count();
    }

    /**
     * @return array{key: string, label: string, ok: bool, detail: string, url: string, action: string}
     */
    private function check(string $key, string $label, bool $ok, string $detail, string $url, string $action): array
    {
        return ['key' => $key, 'label' => $label, 'ok' => $ok, 'detail' => $detail, 'url' => $url, 'action' => $action];
    }
}

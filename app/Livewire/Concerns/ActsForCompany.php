<?php

namespace App\Livewire\Concerns;

use App\Models\Company;
use App\Models\Scopes\CompanyScope;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

/**
 * Écran de l'espace compagnie que l'admin ACCES TRANS ouvre aussi pour une compagnie choisie
 * (Compagnies › ⋯ › …) : à chaque requête, le cloisonnement s'applique à cette compagnie.
 * Un utilisateur de compagnie reste toujours sur la sienne, quel que soit l'identifiant reçu.
 */
trait ActsForCompany
{
    #[Locked]
    public ?int $actingCompanyId = null;

    protected function actForCompany(?int $companyId): void
    {
        if (! $this->managedByAdmin()) {
            return;
        }

        $this->actingCompanyId = Company::query()->findOrFail($companyId ?? abort(404))->id;
        CompanyScope::actAs($this->actingCompanyId);
    }

    public function hydrateActsForCompany(): void
    {
        if ($this->managedByAdmin() && $this->actingCompanyId !== null) {
            CompanyScope::actAs($this->actingCompanyId);
        }
    }

    public function dehydrateActsForCompany(): void
    {
        CompanyScope::actAs(null);
    }

    /**
     * Utilisateur ACCES TRANS (sans compagnie) : il gère les éléments de la compagnie choisie.
     */
    protected function managedByAdmin(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user !== null && $user->company_id === null;
    }

    protected function managedCompany(): ?Company
    {
        return $this->actingCompanyId !== null ? Company::query()->find($this->actingCompanyId) : null;
    }
}

<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Cloisonnement : un acteur rattaché à une compagnie ne voit que les données de sa compagnie.
 * Un utilisateur ACCES TRANS (sans compagnie) peut agir pour le compte d'une compagnie le temps d'une requête
 * (actAs), quand il gère ses éléments depuis la console : le même cloisonnement s'applique alors.
 *
 * @implements Scope<Model>
 */
class CompanyScope implements Scope
{
    /**
     * @param  Builder<covariant Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $companyId = self::currentCompanyId();

        if ($companyId !== null) {
            $builder->where($model->qualifyColumn('company_id'), $companyId);
        }
    }

    private const ACTING_KEY = 'company-scope.acting-for';

    public static function currentCompanyId(): ?int
    {
        $actor = Auth::user();

        if ($actor === null) {
            return null;
        }

        $companyId = $actor->getAttribute('company_id');

        if ($companyId === null) {
            return app()->bound(self::ACTING_KEY) ? app(self::ACTING_KEY) : null;
        }

        return (int) $companyId;
    }

    /**
     * Fait agir l'utilisateur ACCES TRANS pour le compte d'une compagnie (null : fin de la délégation).
     * Sans effet pour un utilisateur rattaché à une compagnie, qui reste sur la sienne.
     */
    public static function actAs(?int $companyId): void
    {
        if ($companyId === null) {
            app()->forgetInstance(self::ACTING_KEY);

            return;
        }

        app()->instance(self::ACTING_KEY, $companyId);
    }
}

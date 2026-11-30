<?php

namespace App\Livewire\Admin;

use App\Enums\EventStatus;
use App\Enums\Offer;
use App\Enums\Permission;
use App\Enums\PromoterStatus;
use App\Livewire\Admin\Events\StatusPanel;
use App\Livewire\Concerns\AuthorizesPermission;
use App\Models\Company;
use App\Models\Event;
use App\Models\EventCategory;
use App\Models\Promoter;
use App\Models\Venue;
use App\Services\CompanyReadiness;
use App\Services\EventReadiness;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Console ACCES EVENT · Documentation : guide pas à pas pour créer un événement complet et rendre une compagnie
 * opérationnelle, suivi de l'état réel des compagnies et des événements en préparation, avec un lien vers chaque
 * élément manquant.
 */
class Documentation extends Component
{
    use AuthorizesPermission;

    /** Compagnie à afficher seule dans « État des compagnies » (null : toutes). */
    #[Url(as: 'compagnie')]
    public ?int $companyId = null;

    protected function permission(): Permission
    {
        return Permission::EventsView;
    }

    public function render(CompanyReadiness $companyReadiness, EventReadiness $eventReadiness): View
    {
        $companies = Company::query()
            ->where('is_active', true)
            ->when($this->companyId !== null, fn ($query) => $query->whereKey($this->companyId))
            ->orderBy('name')
            ->get()
            ->map(fn (Company $company): array => ['company' => $company, 'checks' => $companyReadiness->checks($company)]);

        $events = Event::query()
            ->with(['venue', 'company'])
            ->whereIn('status', [EventStatus::Draft, EventStatus::Proposed, EventStatus::Negotiating, EventStatus::Accepted, EventStatus::OnSale])
            ->where('ends_at', '>', now())
            ->orderBy('starts_at')
            ->get()
            ->map(fn (Event $event): array => ['event' => $event, 'checks' => $eventReadiness->checks($event)]);

        return view('livewire.admin.documentation', [
            'companies' => $companies,
            'events' => $events,
            'checkSteps' => StatusPanel::CHECK_STEPS,
            'prerequisites' => [
                'venues' => Venue::query()->count(),
                'categories' => EventCategory::query()->where('is_active', true)->count(),
                'promoters' => Promoter::query()->where('status', PromoterStatus::Approved)->count(),
                'offers' => count(Offer::available()),
            ],
            'zones' => (array) config('eventtrans.events.zones'),
            'feeRate' => config('eventtrans.events.default_fee_rate'),
        ]);
    }
}

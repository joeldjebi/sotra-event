<?php

namespace App\Livewire\Site;

use App\Enums\EventStatus;
use App\Enums\Offer;
use App\Enums\SalesChannel;
use App\Models\Customer;
use App\Models\EventCategory;
use App\Services\Sales\EventCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Accueil « Événements » (SP-01 à SP-03) : salutation, recherche, catégories, filtres (période, commune de départ,
 * offre, prix maximal), événement mis en avant, liste. Mêmes filtres que l'API mobile (GET /events).
 */
#[Layout('components.layouts.site', ['width' => 'max-w-4xl'])]
#[Title('Événements')]
class Home extends Component
{
    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'categorie', except: '')]
    public string $category = '';

    #[Url(as: 'commune', except: '')]
    public string $commune = '';

    #[Url(as: 'du', except: '')]
    public string $dateFrom = '';

    #[Url(as: 'au', except: '')]
    public string $dateTo = '';

    #[Url(as: 'offre', except: '')]
    public string $offer = '';

    #[Url(as: 'prix', except: '')]
    public string $maxPrice = '';

    public bool $showFilters = false;

    public function resetFilters(): void
    {
        $this->reset(['commune', 'dateFrom', 'dateTo', 'offer', 'maxPrice']);
        $this->showFilters = false;
    }

    /**
     * Raccourcis de période : ce week-end, cette semaine, ce mois.
     */
    public function period(string $period): void
    {
        $today = now()->startOfDay();
        [$from, $to] = match ($period) {
            'week-end' => [$today->isWeekend() ? $today->copy() : $today->copy()->next('Saturday'), ($today->isWeekend() ? $today->copy() : $today->copy()->next('Saturday'))->endOfWeek()],
            'semaine' => [$today->copy(), $today->copy()->endOfWeek()],
            'mois' => [$today->copy(), $today->copy()->endOfMonth()],
            default => [null, null],
        };

        $this->dateFrom = $from?->toDateString() ?? '';
        $this->dateTo = $to?->toDateString() ?? '';
    }

    /**
     * Filtres renseignés, au format attendu par EventCatalog::listing.
     *
     * @return array{category?: string, commune?: string, date_from?: string, date_to?: string, offer?: string, max_price?: int}
     */
    private function filters(): array
    {
        $filters = [];

        if ($this->category !== '') {
            $filters['category'] = $this->category;
        }

        if (array_key_exists($this->commune, $this->communes())) {
            $filters['commune'] = $this->commune;
        }

        if ($this->validDate($this->dateFrom) !== '') {
            $filters['date_from'] = $this->dateFrom;
        }

        if ($this->validDate($this->dateTo) !== '') {
            $filters['date_to'] = $this->dateTo;
        }

        if (Offer::tryFrom($this->offer) !== null) {
            $filters['offer'] = $this->offer;
        }

        if (ctype_digit($this->maxPrice)) {
            $filters['max_price'] = (int) $this->maxPrice;
        }

        return $filters;
    }

    private function validDate(string $date): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : '';
    }

    /**
     * @return array<string, string>
     */
    private function communes(): array
    {
        return (array) config('eventtrans.communes');
    }

    public function render(EventCatalog $catalog): View
    {
        $filters = $this->filters();
        $events = $catalog->listing(SalesChannel::Web, $this->search, $filters);
        $customer = auth('customer')->user();
        $browsing = $this->search === '' && $filters === [];

        return view('livewire.site.home', [
            'featured' => $browsing ? $events->firstWhere('featured', true) : null,
            'events' => $events,
            'firstName' => $customer instanceof Customer ? $customer->first_name : null,
            'categories' => EventCategory::query()
                ->where('is_active', true)
                ->whereHas('events', fn (Builder $query) => $query->withoutGlobalScopes()
                    ->where('status', EventStatus::OnSale)
                    ->where('ends_at', '>', now())
                    ->whereJsonContains('channels', SalesChannel::Web->value))
                ->orderBy('position')
                ->orderBy('name')
                ->get(['name', 'slug']),
            'communes' => $this->communes(),
            'offers' => Offer::available(),
            'activeFilters' => count(array_diff_key($filters, ['category' => true])),
            'browsing' => $browsing,
        ]);
    }
}

<?php

namespace App\Livewire\Site;

use App\Models\Customer;
use App\Models\Pass;
use App\Support\PassGroups;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Mes Pass, à venir et passés (SP-20).
 */
#[Layout('components.layouts.site')]
#[Title('Mes Pass')]
class PassesIndex extends Component
{
    #[Url(as: 'periode', except: 'a-venir')]
    public string $period = 'a-venir';

    public function render(): View
    {
        /** @var Customer $customer */
        $customer = auth('customer')->user();
        // Mêmes listes que l'app (GET /me/passes) : à venir, historique (« Passés »), mes achats.
        $status = match ($this->period) {
            'passes' => 'history',
            'achats' => 'purchased',
            default => 'upcoming',
        };

        return view('livewire.site.passes-index', [
            'customer' => $customer,
            // Regroupés par événement (quelle que soit la commande), puis par offre et type de trajet.
            'events' => PassGroups::byEvent(Pass::appList($customer, $status)->get(), soonestFirst: $status === 'upcoming'),
        ]);
    }
}

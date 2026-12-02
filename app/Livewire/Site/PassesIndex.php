<?php

namespace App\Livewire\Site;

use App\Enums\PassStatus;
use App\Models\Customer;
use App\Models\Pass;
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
        $past = $this->period === 'passes';
        // « Mes achats » : tous les Pass que j'ai payés, même offerts ou transférés depuis (sans QR pour ceux-là).
        $purchased = $this->period === 'achats';

        return view('livewire.site.passes-index', [
            'customer' => $customer,
            'passes' => Pass::query()
                ->with(['event.venue', 'boardingPoint', 'holder', 'sharedWith', 'transfers'])
                ->visibleTo($customer)
                ->whereIn('status', PassStatus::owned())
                ->when($purchased, fn ($query) => $query->whereHas('order', fn ($order) => $order->withoutGlobalScopes()->where('customer_id', $customer->id)))
                ->unless($purchased, fn ($query) => $query->inHistoryOf($customer, $past))
                ->when($past || $purchased, fn ($query) => $query->orderByDesc('id'), fn ($query) => $query->orderBy('id'))
                ->get(),
        ]);
    }
}

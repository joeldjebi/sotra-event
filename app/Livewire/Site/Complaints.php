<?php

namespace App\Livewire\Site;

use App\Models\Complaint;
use App\Models\Customer;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Mes réclamations : suivi des réclamations faites depuis un Pass (statut, réponse de la compagnie), comme
 * `GET /me/complaints` dans l'application.
 */
#[Layout('components.layouts.site')]
#[Title('Mes réclamations')]
class Complaints extends Component
{
    public function render(): View
    {
        $customer = auth('customer')->user();
        abort_unless($customer instanceof Customer, 403);

        return view('livewire.site.complaints', [
            'complaints' => Complaint::query()->withoutGlobalScopes()
                ->with(['event', 'pass'])
                ->where('customer_id', $customer->id)
                ->latest('id')
                ->get(),
        ]);
    }
}

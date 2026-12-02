<?php

namespace App\Livewire\Admin;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Livewire\Concerns\AuthorizesPermission;
use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\Customer;
use App\Models\OutboundMessage;
use App\Models\Pass;
use App\Models\PassTransfer;
use App\Models\Refund;
use App\Models\Review;
use App\Models\SmsMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Console · Fiche complète d'un spectateur (consultation seule) : profil et sessions, commandes et paiements,
 * Pass détenus (statut, montées, partage), Pass offerts, transferts reçus et donnés, remboursements,
 * réclamations et avis, messages envoyés (SMS, push). Chaque ouverture est inscrite au journal d'audit.
 */
class CustomerDetail extends Component
{
    use AuthorizesPermission;

    #[Locked]
    public int $customerId;

    #[Url(as: 'onglet', except: 'resume')]
    public string $tab = 'resume';

    protected function permission(): Permission
    {
        return Permission::MobileUsersView;
    }

    public function mount(int $customerId): void
    {
        $this->customerId = Customer::query()->findOrFail($customerId)->id;
        AuditLog::record('customer_viewed', Customer::query()->find($customerId));
    }

    public function render(): View
    {
        $customer = Customer::query()->withCount(['tokens', 'pushDevices'])->findOrFail($this->customerId);
        $tabs = ['resume', 'commandes', 'pass', 'transferts', 'remboursements', 'reclamations', 'messages'];
        $this->tab = in_array($this->tab, $tabs, true) ? $this->tab : 'resume';

        $orders = $customer->orders()
            ->with(['event:id,name,starts_at', 'items.boardingPoint:id,commune,place', 'payments' => fn ($query) => $query->latest('id'), 'passes.holder:id,first_name,last_name,phone'])
            ->latest('id')
            ->get();

        $passes = Pass::query()->withoutGlobalScopes()
            ->where(fn (Builder $query) => $query->where('holder_id', $customer->id)->orWhere('shared_with_id', $customer->id))
            ->with(['event:id,name,starts_at,ends_at', 'boardingPoint:id,commune,place', 'order:id,reference,customer_id', 'order.customer:id,first_name,last_name,phone',
                'sharedWith:id,first_name,last_name,phone', 'holder:id,first_name,last_name,phone', 'refund', 'scans' => fn ($query) => $query->orderBy('scanned_at')])
            ->latest('id')
            ->get();

        $transfers = PassTransfer::query()
            ->where(fn (Builder $query) => $query->where('from_customer_id', $customer->id)->orWhere('to_customer_id', $customer->id))
            ->with(['pass' => fn ($query) => $query->withoutGlobalScopes()->with('event:id,name'), 'from:id,first_name,last_name,phone', 'to:id,first_name,last_name,phone'])
            ->latest('id')
            ->get();

        $paidOrders = $orders->where('status', OrderStatus::Paid);

        return view('livewire.admin.customer-detail', [
            'customer' => $customer,
            'orders' => $orders,
            'passes' => $passes,
            // Pass achetés par ce spectateur et détenus par quelqu'un d'autre (offerts ou transférés).
            'givenPasses' => $orders->flatMap->passes->filter(fn (Pass $pass) => $pass->holder_id !== $customer->id)->values(),
            'transfers' => $transfers,
            'refunds' => Refund::query()->withoutGlobalScopes()->where('customer_id', $customer->id)->with(['pass' => fn ($query) => $query->withoutGlobalScopes(), 'event:id,name', 'processor:id,name'])->latest('id')->get(),
            'complaints' => Complaint::query()->withoutGlobalScopes()->where('customer_id', $customer->id)->with('event:id,name')->latest('id')->get(),
            'reviews' => Review::query()->withoutGlobalScopes()->where('customer_id', $customer->id)->with(['event:id,name', 'pass' => fn ($query) => $query->withoutGlobalScopes()])->latest('id')->get(),
            'sms' => SmsMessage::query()->where('to', $customer->phone)->latest('id')->limit(50)->get(),
            'notifications' => OutboundMessage::query()->whereIn('recipient', ['customer:'.$customer->id, $customer->phone])->latest('id')->limit(50)->get(),
            'devices' => $customer->pushDevices()->latest('id')->get(),
            'stats' => [
                'orders' => $orders->count(),
                'paid_orders' => $paidOrders->count(),
                'spent' => (int) $paidOrders->sum('total'),
                'passes_bought' => (int) $paidOrders->sum('quantity'),
                'passes_held' => $passes->where('holder_id', $customer->id)->count(),
                'payments_failed' => $orders->flatMap->payments->where('status', PaymentStatus::Failed)->count(),
                'refunded' => (int) Refund::query()->withoutGlobalScopes()->where('customer_id', $customer->id)->sum('amount'),
            ],
        ]);
    }
}

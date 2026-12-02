<?php

namespace App\Livewire\Admin;

use App\Actions\Customers\DeleteCustomerAccount;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Exceptions\ApiException;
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
use App\Rules\ValidPhoneNumber;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * Console · Fiche complète d'un spectateur : profil et sessions, commandes et paiements, Pass détenus (statut,
 * montées, partage), Pass offerts, transferts reçus et donnés, remboursements, réclamations et avis, messages
 * envoyés (SMS, push). Chaque ouverture est inscrite au journal d'audit.
 *
 * Avec le droit « gérer les utilisateurs mobiles » : modifier le profil, suspendre ou réactiver le compte,
 * déconnecter ses appareils, supprimer le compte (mêmes règles que la suppression par le spectateur). Chaque action
 * est inscrite au journal d'audit.
 */
class CustomerDetail extends Component
{
    use AuthorizesPermission;

    #[Locked]
    public int $customerId;

    #[Url(as: 'onglet', except: 'resume')]
    public string $tab = 'resume';

    public bool $showEdit = false;

    public string $firstName = '';

    public string $lastName = '';

    public string $email = '';

    public string $phone = '';

    public bool $showDisable = false;

    public string $disableReason = '';

    public bool $showDelete = false;

    public string $deleteConfirmation = '';

    protected function permission(): Permission
    {
        return Permission::MobileUsersView;
    }

    protected function managePermission(): Permission
    {
        return Permission::MobileUsersManage;
    }

    public function edit(): void
    {
        $customer = $this->manageable();
        $this->resetValidation();
        $this->firstName = (string) $customer->first_name;
        $this->lastName = (string) $customer->last_name;
        $this->email = (string) $customer->email;
        $this->phone = $customer->phone;
        $this->showEdit = true;
    }

    public function saveProfile(): void
    {
        $customer = $this->manageable();

        $this->validate([
            'firstName' => ['nullable', 'string', 'max:60'],
            'lastName' => ['nullable', 'string', 'max:60'],
            'email' => ['nullable', 'email', 'max:120'],
            'phone' => ['required', 'string', new ValidPhoneNumber],
        ], attributes: ['firstName' => 'prénom', 'lastName' => 'nom', 'email' => 'e-mail', 'phone' => 'téléphone']);

        $phone = PhoneNumber::parse($this->phone)->e164;

        if (Customer::query()->where('phone', $phone)->whereKeyNot($customer->id)->exists()) {
            $this->addError('phone', 'Ce numéro est déjà celui d\'un autre spectateur.');

            return;
        }

        $before = $customer->only(['first_name', 'last_name', 'email', 'phone']);
        $customer->forceFill([
            'first_name' => trim($this->firstName) ?: null,
            'last_name' => trim($this->lastName) ?: null,
            'email' => trim($this->email) ?: null,
            'phone' => $phone,
        ])->save();

        AuditLog::record('customer_updated', $customer, $before, $customer->only(['first_name', 'last_name', 'email', 'phone']));
        $this->showEdit = false;
        $this->notify('Profil du spectateur enregistré.');
    }

    public function confirmDisable(): void
    {
        $this->manageable();
        $this->resetValidation();
        $this->disableReason = '';
        $this->showDisable = true;
    }

    /**
     * Suspend le compte : plus aucune connexion (app et site), sessions et téléphones déconnectés. Ses Pass restent
     * valides : un Pass déjà acheté se présente toujours au bus.
     */
    public function disable(): void
    {
        $customer = $this->manageable();
        $this->validate(['disableReason' => ['required', 'string', 'min:3', 'max:300']], attributes: ['disableReason' => 'motif']);

        $customer->forceFill(['disabled_at' => now(), 'disabled_reason' => trim($this->disableReason)])->save();
        $sessions = $customer->tokens()->count();
        $customer->tokens()->delete();

        AuditLog::record('customer_disabled', $customer, [], ['reason' => $customer->disabled_reason, 'sessions_closed' => $sessions]);
        $this->showDisable = false;
        $this->notify('Compte suspendu : le spectateur ne peut plus se connecter.');
    }

    public function enable(): void
    {
        $customer = $this->manageable();
        $before = ['disabled_at' => $customer->disabled_at?->toIso8601String(), 'reason' => $customer->disabled_reason];
        $customer->forceFill(['disabled_at' => null, 'disabled_reason' => null])->save();

        AuditLog::record('customer_enabled', $customer, $before, []);
        $this->notify('Compte réactivé : le spectateur peut de nouveau se connecter.');
    }

    /**
     * Déconnecte tous les appareils (téléphone perdu, compte partagé) : le spectateur se reconnecte par code SMS.
     */
    public function logoutDevices(): void
    {
        $customer = $this->manageable();
        $sessions = $customer->tokens()->count();
        $customer->tokens()->delete();

        AuditLog::record('customer_sessions_closed', $customer, [], ['sessions_closed' => $sessions]);
        $this->notify("{$sessions} session(s) fermée(s).");
    }

    public function confirmDelete(): void
    {
        $this->manageable();
        $this->resetValidation();
        $this->deleteConfirmation = '';
        $this->showDelete = true;
    }

    /**
     * Supprime le compte comme le ferait le spectateur : données personnelles effacées, ventes conservées sans lien
     * avec la personne. Refusé tant qu'il détient un Pass pour un événement à venir.
     */
    public function deleteAccount(DeleteCustomerAccount $deletion): ?Redirector
    {
        $customer = $this->manageable();

        if (trim($this->deleteConfirmation) !== 'SUPPRIMER') {
            $this->addError('deleteConfirmation', 'Saisissez SUPPRIMER pour confirmer.');

            return null;
        }

        try {
            $deletion->handle($customer, 'console');
        } catch (ApiException $exception) {
            $this->addError('deleteConfirmation', str_replace('Vous détenez', 'Ce spectateur détient', $exception->getMessage()));

            return null;
        }

        session()->flash('flash', 'Compte du spectateur supprimé (données personnelles effacées).');

        return $this->redirectRoute('admin.mobile-users');
    }

    /**
     * Spectateur sur lequel agir : droit de gestion requis, compte non supprimé.
     */
    private function manageable(): Customer
    {
        $this->authorizeManage();
        $customer = Customer::query()->findOrFail($this->customerId);
        abort_if($customer->anonymized_at !== null, 409, 'Compte déjà supprimé.');

        return $customer;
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

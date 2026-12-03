<?php

namespace App\Livewire\Admin;

use App\Actions\Customers\DeleteCustomerAccount;
use App\Enums\OrderStatus;
use App\Enums\PassStatus;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Exceptions\ApiException;
use App\Http\Resources\Api\V1\OrderResource;
use App\Http\Resources\Api\V1\PassResource;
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
use App\Support\PassGroups;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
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

    /** Réponse de l'API affichée (vue de l'app pour ce spectateur). */
    public bool $showApi = false;

    public string $apiTitle = '';

    public string $apiJson = '';

    /** Vue de « Mes Pass » montrée dans l'onglet « Réponse de l'app » (paramètre status de GET /me/passes). */
    #[Url(as: 'vue', except: 'history')]
    public string $appListStatus = 'history';

    /** Réponse regroupée par événement (`group=event`, accordéon de l'app) : affichée par défaut ; décocher pour la liste plate. */
    #[Url(as: 'regroupe', except: true)]
    public bool $appListGrouped = true;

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

    /**
     * Réponse JSON que l'app de ce spectateur reçoit pour un Pass (`GET /passes/{code}`) ou une commande
     * (`GET /orders/{reference}`), calculée comme s'il faisait l'appel. Les secrets du QR (jeton signé, secret du code
     * tournant, lien public signé) sont masqués : la console ne doit pas permettre de recopier un QR valide.
     */
    public function showApiResponse(string $kind, int $id): void
    {
        $customer = Customer::query()->findOrFail($this->customerId);
        $request = Request::create('/api/v1');
        $request->setUserResolver(fn () => $customer);

        if ($kind === 'order') {
            $order = $customer->orders()->with(['event', 'boardingPoint', 'passes', 'items.boardingPoint'])->findOrFail($id);
            $data = (new OrderResource($order))->resolve($request);
            $this->apiTitle = "GET /api/v1/orders/{$order->reference}";
        } else {
            $pass = Pass::query()->withoutGlobalScopes()->visibleTo($customer)
                ->with(['event.venue', 'event.dropZones', 'boardingPoint.stops', 'boardingStop.boardingPoint', 'outboundMission', 'holder', 'sharedWith', 'transfers.to', 'scans', 'refund'])
                ->findOrFail($id);
            $data = $this->maskSecrets((new PassResource($pass))->resolve($request));
            $this->apiTitle = 'GET /api/v1/passes/'.($pass->code ?? $pass->id);
        }

        $this->apiJson = (string) json_encode(['data' => $data], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->showApi = true;
    }

    /**
     * Réponse exacte de GET /me/passes?status=… pour ce spectateur (même requête que l'API), secrets du QR masqués.
     */
    private function appListJson(Customer $customer): string
    {
        $query = ['status' => $this->appListStatus] + ($this->appListGrouped ? ['group' => 'event'] : []);
        $request = Request::create('/api/v1/me/passes', 'GET', $query);
        $request->setUserResolver(fn () => $customer);
        $passes = Pass::appList($customer, $this->appListStatus)->get();

        $data = $this->appListGrouped
            ? array_map(fn (array $event): array => [
                ...$event,
                'groups' => array_map(fn (array $group): array => [
                    ...$group,
                    'passes' => array_map(fn (array $pass): array => $this->maskSecrets($pass), $group['passes']),
                ], $event['groups']),
            ], PassGroups::toApiArray($passes, $request, soonestFirst: $this->appListStatus === 'upcoming'))
            : array_map(fn (array $pass): array => $this->maskSecrets($pass), PassResource::collection($passes)->resolve($request));

        return (string) json_encode(['data' => $data], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function maskSecrets(array $data): array
    {
        $mask = fn (mixed $value): mixed => is_string($value) && $value !== '' ? mb_substr($value, 0, 12).'… (masqué)' : $value;

        $data['qr_token'] = $mask($data['qr_token'] ?? null);
        $data['public_url'] = $mask($data['public_url'] ?? null);

        if (is_array($data['qr'] ?? null)) {
            $data['qr']['token'] = $mask($data['qr']['token'] ?? null);
            $data['qr']['totp_secret_hex'] = $mask($data['qr']['totp_secret_hex'] ?? null);
        }

        foreach (['apple_url', 'google_url'] as $key) {
            if (isset($data['wallet'][$key])) {
                $data['wallet'][$key] = $mask($data['wallet'][$key]);
            }
        }

        return $data;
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
        $tabs = ['resume', 'commandes', 'pass', 'transferts', 'remboursements', 'reclamations', 'messages', 'api'];
        $this->tab = in_array($this->tab, $tabs, true) ? $this->tab : 'resume';

        $orders = $customer->orders()
            ->with(['event:id,name,starts_at', 'items.boardingPoint:id,commune,place', 'payments' => fn ($query) => $query->latest('id'), 'passes.holder:id,first_name,last_name,phone'])
            ->latest('id')
            ->get();

        // Exactement les Pass que l'app lui montre (GET /me/passes) : les siens, ceux partagés avec lui, ceux qu'il a
        // offerts ou transférés (sans QR), rangés « À venir » ou « Historique » comme dans l'app.
        $passes = Pass::query()->withoutGlobalScopes()
            ->visibleTo($customer)
            ->whereIn('status', PassStatus::owned())
            ->with(['event:id,name,starts_at,ends_at', 'boardingPoint:id,commune,place', 'order:id,reference,customer_id', 'order.customer:id,first_name,last_name,phone',
                'sharedWith:id,first_name,last_name,phone', 'holder:id,first_name,last_name,phone', 'refund', 'scans' => fn ($query) => $query->orderBy('scanned_at')])
            ->latest('id')
            ->get();
        $historyIds = Pass::query()->withoutGlobalScopes()->visibleTo($customer)->whereIn('status', PassStatus::owned())->inHistoryOf($customer)->pluck('id')->all();

        $transfers = PassTransfer::query()
            ->where(fn (Builder $query) => $query->where('from_customer_id', $customer->id)->orWhere('to_customer_id', $customer->id))
            ->with(['pass' => fn ($query) => $query->withoutGlobalScopes()->with('event:id,name'), 'from:id,first_name,last_name,phone', 'to:id,first_name,last_name,phone'])
            ->latest('id')
            ->get();

        $paidOrders = $orders->where('status', OrderStatus::Paid);

        $this->appListStatus = in_array($this->appListStatus, ['upcoming', 'history', 'purchased', 'all'], true) ? $this->appListStatus : 'history';

        return view('livewire.admin.customer-detail', [
            'appListJson' => $this->tab === 'api' ? $this->appListJson($customer) : null,
            'customer' => $customer,
            'orders' => $orders,
            'passes' => $passes,
            'historyIds' => $historyIds,
            'roles' => $passes->mapWithKeys(fn (Pass $pass) => [$pass->id => $pass->roleFor($customer)])->all(),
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

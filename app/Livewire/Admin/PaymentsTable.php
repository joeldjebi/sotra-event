<?php

namespace App\Livewire\Admin;

use App\Actions\Payments\VerifyPayment;
use App\Contracts\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Integrations\Payment\FineoPayAggregator;
use App\Livewire\Concerns\AuthorizesPermission;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Console · Paiements : historique de toutes les tentatives de paiement (référence PAY-…, transaction FineoPay TRX…,
 * commande, spectateur, montant, statut et motif d'échec), avec les notifications reçues de FineoPay et une
 * vérification à la demande ; et, dans un second onglet, les transactions du compte FineoPay lues en direct,
 * rapprochées de nos paiements (une transaction sans paiement correspondant est signalée).
 */
class PaymentsTable extends Component
{
    use AuthorizesPermission, WithPagination;

    #[Url(as: 'onglet', except: 'paiements')]
    public string $tab = 'paiements';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'statut', except: '')]
    public string $status = '';

    #[Url(as: 'periode', except: '30')]
    public string $period = '30';

    /** Page des transactions FineoPay (onglet « Transactions FineoPay »). */
    public int $fineoPage = 1;

    public ?int $viewingId = null;

    public bool $showDetails = false;

    protected function permission(): Permission
    {
        return Permission::PassesManage;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status', 'period'], true)) {
            $this->resetPage();
        }
    }

    public function show(int $paymentId): void
    {
        $this->viewingId = Payment::query()->findOrFail($paymentId)->id;
        $this->showDetails = true;
    }

    /**
     * Relit le statut chez FineoPay (sans attendre le callback ni la vérification des 5 minutes) et l'applique.
     */
    public function verify(int $paymentId, VerifyPayment $verify): void
    {
        $payment = Payment::query()->findOrFail($paymentId);

        if ($payment->status !== PaymentStatus::Pending) {
            $this->notify("Paiement déjà {$payment->status->label()} : rien à vérifier.");

            return;
        }

        $status = $verify->handle($payment);
        AuditLog::record('payment_verified', $payment, [], ['status' => $status->value]);

        $this->notify(match ($status) {
            PaymentStatus::Succeeded => 'FineoPay confirme le paiement : commande payée, Pass émis.',
            PaymentStatus::Failed => 'FineoPay indique un échec : paiement marqué échoué.',
            default => 'Toujours en attente chez FineoPay (ou vérifié il y a moins de 10 secondes).',
        }, $status === PaymentStatus::Failed ? 'danger' : 'success');
    }

    public function fineoPrevious(): void
    {
        $this->fineoPage = max(1, $this->fineoPage - 1);
    }

    public function fineoNext(): void
    {
        $this->fineoPage++;
    }

    /**
     * @return Builder<Payment>
     */
    private function query(): Builder
    {
        $term = trim($this->search);
        $phone = $term !== '' && PhoneNumber::isValid($term) ? PhoneNumber::parse($term)->e164 : null;

        return Payment::query()
            ->with(['order' => fn ($query) => $query->withoutGlobalScopes()->with(['event:id,name', 'customer:id,first_name,last_name,phone'])])
            ->when($this->status !== '', fn ($query) => $query->where('status', $this->status))
            ->when($this->period !== 'tout', fn ($query) => $query->where('created_at', '>=', $this->period === 'jour' ? now()->startOfDay() : now()->subDays((int) $this->period)))
            ->when($term !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('provider_reference', 'ilike', '%'.$this->escape($term).'%')
                ->orWhere('operator_reference', 'ilike', '%'.$this->escape($term).'%')
                ->orWhereHas('order', fn ($order) => $order->withoutGlobalScopes()->where('reference', 'ilike', '%'.$this->escape($term).'%'))
                ->when($phone, fn ($byPhone) => $byPhone
                    ->orWhere('msisdn', $phone)
                    ->orWhereHas('order.customer', fn ($customer) => $customer->where('phone', $phone)))));
    }

    private function escape(string $term): string
    {
        return str_replace(['%', '_'], ['\%', '\_'], $term);
    }

    public function render(PaymentGateway $gateway): View
    {
        $base = $this->query();
        $stats = (clone $base)->reorder()->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw('count(*) filter (where status = ?) as succeeded', [PaymentStatus::Succeeded->value])
            ->selectRaw('count(*) filter (where status = ?) as failed', [PaymentStatus::Failed->value])
            ->selectRaw('count(*) filter (where status = ?) as pending', [PaymentStatus::Pending->value])
            ->selectRaw('coalesce(sum(amount) filter (where status = ?), 0) as collected', [PaymentStatus::Succeeded->value])
            ->first();

        $viewing = $this->viewingId ? Payment::query()
            ->with(['order' => fn ($query) => $query->withoutGlobalScopes()->with(['event:id,name', 'customer:id,first_name,last_name,phone', 'items.boardingPoint:id,commune,place', 'passes:id,order_id,code,status'])])
            ->find($this->viewingId) : null;

        return view('livewire.admin.payments-table', [
            'payments' => $this->tab === 'paiements' ? $base->latest('id')->paginate(25) : null,
            'stats' => $stats,
            'statuses' => collect(PaymentStatus::cases())->mapWithKeys(fn (PaymentStatus $status) => [$status->value => $status->label()])->all(),
            'viewing' => $viewing,
            'callbacks' => $viewing ? PaymentEvent::query()->where('provider_reference', $viewing->provider_reference)->latest('id')->get() : collect(),
            'fineo' => $this->tab === 'fineopay' ? $this->fineoTransactions($gateway) : null,
        ]);
    }

    /**
     * Transactions FineoPay de la page demandée, chacune rapprochée de notre paiement (référence PAY-… dans le titre
     * du lien, ou référence TRX… connue).
     *
     * @return array{available: bool, error: string|null, total: int|null, rows: list<array<string, mixed>>}
     */
    private function fineoTransactions(PaymentGateway $gateway): array
    {
        if (! $gateway instanceof FineoPayAggregator) {
            return ['available' => false, 'error' => null, 'total' => null, 'rows' => []];
        }

        $page = $gateway->transactionsPage($this->fineoPage, 50);
        $titles = collect($page['transactions'])->map(fn (array $transaction): string => (string) data_get($transaction, 'payLink.title').' '.data_get($transaction, 'description'));
        preg_match_all('/PAY-[A-Z0-9]{12}/', $titles->implode(' '), $matches);
        $references = collect($page['transactions'])->pluck('reference')->filter()->all();

        $payments = Payment::query()->with(['order' => fn ($query) => $query->withoutGlobalScopes()->select(['id', 'reference', 'customer_id', 'event_id'])])
            ->where(fn ($query) => $query->whereIn('provider_reference', $matches[0])->orWhereIn('operator_reference', $references))
            ->get();

        $rows = collect($page['transactions'])->map(function (array $transaction) use ($payments): array {
            $title = (string) data_get($transaction, 'payLink.title');
            preg_match('/PAY-[A-Z0-9]{12}/', $title.' '.data_get($transaction, 'description'), $found);
            $payment = $payments->first(fn (Payment $payment): bool => $payment->provider_reference === ($found[0] ?? null)
                || ($payment->operator_reference !== null && $payment->operator_reference === data_get($transaction, 'reference')));

            return [
                'reference' => data_get($transaction, 'reference'),
                'date' => data_get($transaction, 'date'),
                'amount' => (int) round((float) data_get($transaction, 'amount')),
                'fees' => (int) round((float) data_get($transaction, 'fees')),
                'status' => (string) data_get($transaction, 'status'),
                'canal' => data_get($transaction, 'canal'),
                'client' => data_get($transaction, 'clientAccountNumber'),
                'direction' => data_get($transaction, 'direction'),
                'title' => Str::limit($title, 80),
                'payment' => $payment,
            ];
        })->all();

        return ['available' => true, 'error' => $page['error'], 'total' => $page['total'], 'rows' => $rows];
    }
}

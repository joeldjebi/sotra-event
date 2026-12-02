<?php

namespace App\Models;

use App\Enums\Offer;
use App\Enums\PassStatus;
use App\Enums\PassType;
use Database\Factories\PassFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Pass transport : un passager, un événement, un point, une offre, un ou deux segments (RG-01).
 *
 * @property int $id
 * @property int $order_id
 * @property int $event_id
 * @property int $boarding_point_id
 * @property int|null $boarding_stop_id arrêt où le spectateur prévoit de monter (facultatif)
 * @property int $holder_id
 * @property int|null $outbound_mission_id
 * @property int|null $return_mission_id
 * @property Offer $offer
 * @property PassType $pass_type
 * @property string|null $code
 * @property int $token_version
 * @property string|null $qr_secret secret TOTP du QR tournant (hexadécimal), renouvelé quand le Pass est offert
 * @property PassStatus $status
 * @property int $price
 * @property int $fee_amount
 * @property int $commission_amount
 * @property int $company_amount
 * @property Carbon|null $issued_at
 * @property-read Order $order
 * @property-read Event $event
 * @property-read BoardingPoint $boardingPoint
 * @property-read BoardingStop|null $boardingStop
 * @property-read Customer $holder
 * @property int|null $shared_with_id personne avec qui le détenteur partage ce Pass (même QR)
 * @property Carbon|null $shared_at
 * @property-read Customer|null $sharedWith
 */
#[Fillable([
    'order_id', 'event_id', 'boarding_point_id', 'boarding_stop_id', 'holder_id', 'shared_with_id', 'shared_at', 'outbound_mission_id', 'return_mission_id', 'offer', 'pass_type', 'code', 'token_version', 'qr_secret',
    'status', 'price', 'fee_amount', 'commission_amount', 'company_amount', 'issued_at',
])]
class Pass extends Model
{
    /** @use HasFactory<PassFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'token_version' => 1,
    ];

    /** @var list<string> */
    protected $hidden = ['qr_secret'];

    /**
     * Chaque Pass reçoit son secret de QR tournant à la création.
     */
    protected static function booted(): void
    {
        static::creating(function (Pass $pass): void {
            $pass->qr_secret ??= self::newQrSecret();
        });
    }

    public static function newQrSecret(): string
    {
        return bin2hex(random_bytes(20));
    }

    protected function casts(): array
    {
        return [
            'offer' => Offer::class,
            'pass_type' => PassType::class,
            'token_version' => 'integer',
            'status' => PassStatus::class,
            'price' => 'integer',
            'fee_amount' => 'integer',
            'commission_amount' => 'integer',
            'company_amount' => 'integer',
            'issued_at' => 'datetime',
            'shared_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'code';
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<BoardingPoint, $this>
     */
    public function boardingPoint(): BelongsTo
    {
        return $this->belongsTo(BoardingPoint::class);
    }

    /**
     * @return BelongsTo<BoardingStop, $this>
     */
    public function boardingStop(): BelongsTo
    {
        return $this->belongsTo(BoardingStop::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function holder(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'holder_id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function sharedWith(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'shared_with_id');
    }

    /** Rôles d'un spectateur face à un Pass. */
    public const ROLE_OWNER = 'owner';

    public const ROLE_SHARED_WITH_ME = 'shared_with_me';

    public const ROLE_GIFTED = 'gifted';

    /**
     * Pass visibles par un spectateur : les siens, ceux qu'on lui partage, et ceux qu'il a offerts (achetés pour
     * quelqu'un d'autre ou transférés), qu'il voit en consultation, sans QR.
     *
     * @param  Builder<Pass>  $query
     */
    public function scopeVisibleTo(Builder $query, Customer $customer): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('holder_id', $customer->id)
            ->orWhere('shared_with_id', $customer->id)
            ->orWhereHas('order', fn (Builder $order) => $order->withoutGlobalScopes()->where('customer_id', $customer->id))
            ->orWhereHas('transfers', fn (Builder $transfer) => $transfer->where('from_customer_id', $customer->id)));
    }

    /**
     * Liste « Mes Pass » de l'app pour un spectateur (GET /me/passes), telle que l'API la renvoie : `upcoming`
     * (à venir, utilisables, par défaut), `history` ou `past` (historique : tous ses achats, gardés, offerts ou
     * transférés, plus les Pass terminés, utilisés, annulés ou remboursés), `purchased` (tous les Pass qu'il a
     * achetés), `all` (toute sa liste). Sert aussi à la console pour montrer exactement la même réponse.
     *
     * @return Builder<Pass>
     */
    public static function appList(Customer $customer, string $status = 'upcoming'): Builder
    {
        return self::query()
            ->with(['event.venue', 'event.dropZones', 'boardingPoint.stops', 'boardingStop.boardingPoint', 'outboundMission', 'holder', 'sharedWith', 'transfers.to', 'scans', 'order'])
            ->visibleTo($customer)
            ->whereIn('status', PassStatus::owned())
            ->when($status === 'purchased', fn (Builder $query) => $query->whereHas('order', fn (Builder $order) => $order->withoutGlobalScopes()->where('customer_id', $customer->id)))
            ->when($status === 'upcoming', fn (Builder $query) => $query->inHistoryOf($customer, false))
            // Historique : tous les Pass qu'il a achetés (gardés, offerts ou transférés, chacun avec son statut), plus
            // les Pass terminés, utilisés, annulés ou remboursés qu'on lui a offerts ou partagés.
            ->when(in_array($status, ['history', 'past'], true), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->inHistoryOf($customer))
                ->orWhereHas('order', fn (Builder $order) => $order->withoutGlobalScopes()->where('customer_id', $customer->id))))
            ->when($status === 'upcoming', fn (Builder $query) => $query->orderBy('id'), fn (Builder $query) => $query->orderByDesc('id'));
    }

    /**
     * « Historique » (true) ou « À venir » (false) d'un spectateur : sont dans l'historique les Pass d'un événement
     * terminé, entièrement utilisés, annulés ou remboursés, ceux qu'il a transférés à quelqu'un d'autre et ceux qu'il
     * a achetés pour quelqu'un d'autre (offerts à l'achat) : il les voit encore, mais ne peut plus s'en servir.
     *
     * @param  Builder<Pass>  $query
     */
    public function scopeInHistoryOf(Builder $query, Customer $customer, bool $history = true): void
    {
        $condition = fn (Builder $query) => $query
            ->whereHas('event', fn (Builder $event) => $event->withoutGlobalScopes()->where('ends_at', '<', now()))
            ->orWhereIn('status', [PassStatus::Completed, PassStatus::Cancelled, PassStatus::Refunded])
            ->orWhere(fn (Builder $query) => $query->where('holder_id', '!=', $customer->id)
                ->whereHas('transfers', fn (Builder $transfer) => $transfer->where('from_customer_id', $customer->id)))
            ->orWhere(fn (Builder $query) => $query->where('holder_id', '!=', $customer->id)
                ->where(fn (Builder $query) => $query->whereNull('shared_with_id')->orWhere('shared_with_id', '!=', $customer->id))
                ->whereHas('order', fn (Builder $order) => $order->withoutGlobalScopes()->where('customer_id', $customer->id)));

        $history ? $query->where($condition) : $query->whereNot($condition);
    }

    /**
     * Pourquoi ce Pass est dans l'historique du spectateur (null : il est à venir).
     */
    public function historyReasonFor(Customer $customer): ?string
    {
        return match (true) {
            $this->holder_id !== $customer->id && $this->transfers->contains('from_customer_id', $customer->id) => 'transferred',
            // Acheté pour quelqu'un d'autre : il le voit, sans pouvoir s'en servir.
            $this->holder_id !== $customer->id && $this->shared_with_id !== $customer->id && $this->order->customer_id === $customer->id => 'gifted',
            $this->status === PassStatus::Refunded => 'refunded',
            $this->status === PassStatus::Cancelled => 'cancelled',
            $this->status === PassStatus::Completed => 'used',
            $this->event->ends_at->isPast() => 'event_ended',
            default => null,
        };
    }

    public function isVisibleTo(Customer $customer): bool
    {
        return $this->roleFor($customer) !== null;
    }

    /**
     * Rôle du spectateur : détenteur, destinataire d'un partage, ou personne qui l'a offert (sans QR).
     */
    public function roleFor(Customer $customer): ?string
    {
        return match (true) {
            $this->holder_id === $customer->id => self::ROLE_OWNER,
            $this->shared_with_id === $customer->id => self::ROLE_SHARED_WITH_ME,
            $this->order()->withoutGlobalScopes()->where('customer_id', $customer->id)->exists(),
            $this->transfers()->where('from_customer_id', $customer->id)->exists() => self::ROLE_GIFTED,
            default => null,
        };
    }

    /**
     * Personne qui a offert ce Pass à son détenteur actuel : le dernier transfert vers lui, sinon l'acheteur s'il a
     * acheté pour quelqu'un d'autre ; null si le détenteur l'a acheté lui-même.
     */
    public function offeredBy(): ?Customer
    {
        $transfer = $this->transfers()->where('to_customer_id', $this->holder_id)->latest('id')->with('from')->first();

        if ($transfer !== null) {
            return $transfer->from;
        }

        $buyer = $this->order()->withoutGlobalScopes()->with('customer')->first()?->customer;

        return $buyer !== null && $buyer->id !== $this->holder_id ? $buyer : null;
    }

    /**
     * Un Pass se partage tant qu'il sert encore (aller ou retour à faire).
     */
    public function isShareable(): bool
    {
        return in_array($this->status, [PassStatus::Valid, PassStatus::OutboundUsed, PassStatus::ReturnUsed], true);
    }

    /**
     * L'arrêt de montée se choisit tant que l'aller reste à faire et que le bus aller n'est pas parti.
     */
    public function canChooseStop(): bool
    {
        return $this->status === PassStatus::Valid
            && $this->includesOutbound()
            && $this->event->starts_at->isFuture()
            && ($this->outboundMission === null || $this->outboundMission->actual_departure_at === null);
    }

    /**
     * @return BelongsTo<Mission, $this>
     */
    public function outboundMission(): BelongsTo
    {
        return $this->belongsTo(Mission::class, 'outbound_mission_id');
    }

    /**
     * @return BelongsTo<Mission, $this>
     */
    public function returnMission(): BelongsTo
    {
        return $this->belongsTo(Mission::class, 'return_mission_id');
    }

    /**
     * @return HasMany<PassTransfer, $this>
     */
    public function transfers(): HasMany
    {
        return $this->hasMany(PassTransfer::class);
    }

    /**
     * @return HasOne<Refund, $this>
     */
    public function refund(): HasOne
    {
        return $this->hasOne(Refund::class);
    }

    /**
     * @return HasMany<Scan, $this>
     */
    public function scans(): HasMany
    {
        return $this->hasMany(Scan::class);
    }

    /**
     * @return HasOne<Review, $this>
     */
    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    /**
     * @return HasMany<Complaint, $this>
     */
    public function complaints(): HasMany
    {
        return $this->hasMany(Complaint::class);
    }

    /**
     * Change le statut en respectant les transitions autorisées.
     */
    public function transitionTo(PassStatus $next): void
    {
        if (! $this->status->canTransitionTo($next)) {
            throw new LogicException("Transition de Pass interdite : {$this->status->value} → {$next->value}.");
        }

        $this->update(['status' => $next]);
    }

    public function includesOutbound(): bool
    {
        return $this->pass_type !== PassType::Return;
    }

    public function includesReturn(): bool
    {
        return $this->pass_type !== PassType::Outbound;
    }

    /**
     * « Offrir ce Pass » possible tant que l'aller n'est pas scanné (RG-04).
     */
    public function isTransferable(): bool
    {
        return $this->status === PassStatus::Valid;
    }
}

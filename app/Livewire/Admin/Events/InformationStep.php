<?php

namespace App\Livewire\Admin\Events;

use App\Enums\EventRequestStatus;
use App\Enums\EventStatus;
use App\Enums\Permission;
use App\Enums\Role;
use App\Livewire\Concerns\AuthorizesPermission;
use App\Models\Company;
use App\Models\Event;
use App\Models\EventCategory;
use App\Models\EventRequest;
use App\Models\Promoter;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Component;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * Étape 1 · Informations (AD-01).
 */
class InformationStep extends Component
{
    use AuthorizesPermission;

    public ?Event $event = null;

    public string $name = '';

    public string $description = '';

    public ?int $event_category_id = null;

    public ?int $venue_id = null;

    public string $date = '';

    public string $start_time = '18:00';

    public string $end_time = '23:00';

    public string $doors_time = '';

    public string $estimated_passes = '';

    public ?int $promoter_id = null;

    public ?int $transport_lead_id = null;

    public ?int $company_id = null;

    public string $commission_rate = '10';

    public string $fee_rate = '';

    /** Demande de promoteur à l'origine de l'événement : acceptée à la création. */
    public ?int $eventRequestId = null;

    protected function permission(): Permission
    {
        return Permission::EventsManage;
    }

    public function mount(?Event $event = null, ?int $eventRequestId = null): void
    {
        $this->event = $event;
        $this->fee_rate = (string) config('eventtrans.events.default_fee_rate');

        if ($event === null) {
            $this->prefillFromRequest($eventRequestId);
            $this->preselectOnlyCompany();

            return;
        }

        $this->fill([
            'name' => $event->name,
            'description' => (string) $event->description,
            'event_category_id' => $event->event_category_id,
            'venue_id' => $event->venue_id,
            'date' => $event->starts_at->toDateString(),
            'start_time' => $event->starts_at->format('H:i'),
            'end_time' => $event->ends_at->format('H:i'),
            'doors_time' => (string) $event->doors_open_at?->format('H:i'),
            'estimated_passes' => (string) $event->estimated_passes,
            'promoter_id' => $event->promoter_id,
            'transport_lead_id' => $event->transport_lead_id,
            'company_id' => $event->company_id,
            'commission_rate' => (string) (float) $event->commission_rate,
            'fee_rate' => (string) (float) $event->fee_rate,
        ]);
        $this->transport_lead_id = $this->defaultTransportLead()->id ?? $this->transport_lead_id;
    }

    /**
     * Reprend une demande de promoteur encore à l'étude : nom, date, lieu, promoteur et Pass estimés.
     */
    private function prefillFromRequest(?int $eventRequestId): void
    {
        $request = $eventRequestId === null ? null : EventRequest::query()
            ->where('status', EventRequestStatus::Submitted)
            ->find($eventRequestId);

        if ($request === null) {
            return;
        }

        $this->eventRequestId = $request->id;
        $this->fill([
            'name' => $request->name,
            'description' => (string) $request->description,
            'venue_id' => $request->venue_id,
            'date' => $request->starts_at->toDateString(),
            'start_time' => $request->starts_at->format('H:i'),
            'end_time' => $request->ends_at?->format('H:i') ?? $request->starts_at->copy()->addHours(4)->format('H:i'),
            'estimated_passes' => (string) $request->estimated_passes,
            'promoter_id' => $request->promoter_id,
            'transport_lead_id' => $request->submitted_by,
        ]);
        $this->transport_lead_id = $this->defaultTransportLead()?->id;
    }

    /**
     * Une seule compagnie active : elle est choisie d'office. Plusieurs : l'admin choisit.
     */
    private function preselectOnlyCompany(): void
    {
        $companies = Company::query()->where('is_active', true)->limit(2)->pluck('id');

        if ($companies->count() === 1) {
            $this->company_id = (int) $companies->first();
            $this->updatedCompanyId();
        }
    }

    public function updatedCompanyId(): void
    {
        $company = Company::query()->find($this->company_id);

        if ($company !== null) {
            $this->commission_rate = (string) (float) $company->default_commission_rate;
        }
    }

    public function updatedPromoterId(): void
    {
        $this->transport_lead_id = $this->defaultTransportLead()?->id;
    }

    /**
     * Chef de projet transport du promoteur, choisi d'office : le chef de projet déjà retenu s'il fait toujours
     * partie du promoteur, sinon le premier chef de projet transport actif, à défaut l'administrateur du promoteur.
     */
    private function defaultTransportLead(): ?User
    {
        if ($this->promoter_id === null) {
            return null;
        }

        $candidates = User::query()
            ->where('promoter_id', $this->promoter_id)
            ->where('is_active', true)
            ->role([Role::TransportLead->value, Role::PromoterAdmin->value])
            ->with('roles')
            ->orderBy('id')
            ->get();

        return $candidates->firstWhere('id', $this->transport_lead_id)
            ?? $candidates->first(fn (User $user): bool => $user->hasRole(Role::TransportLead->value))
            ?? $candidates->first();
    }

    /**
     * La compagnie ne change plus une fois l'événement proposé ou accepté : elle s'est engagée (bus, missions,
     * reversements). Tout le reste reste modifiable par l'admin à tout moment.
     */
    public function companyLocked(): bool
    {
        return $this->event !== null && ! $this->event->status->isEditable();
    }

    public function save(): Redirector|RedirectResponse|null
    {
        $this->transport_lead_id = $this->defaultTransportLead()?->id;

        $this->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'event_category_id' => [
                'required',
                // Une catégorie désactivée reste valable pour un événement qui l'avait déjà.
                Rule::exists('event_categories', 'id')->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $this->event?->event_category_id)),
            ],
            'venue_id' => ['required', 'exists:venues,id'],
            'date' => ['required', 'date'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'doors_time' => ['nullable', 'date_format:H:i'],
            'estimated_passes' => ['nullable', 'integer', 'min:1'],
            'promoter_id' => ['required', 'exists:promoters,id'],
            'transport_lead_id' => ['nullable', Rule::exists('users', 'id')->where('promoter_id', $this->promoter_id)],
            'company_id' => ['required', Rule::exists('companies', 'id')->where('is_active', true)],
            'commission_rate' => ['required', 'numeric', 'between:0,100'],
            'fee_rate' => ['required', 'numeric', 'between:0,100'],
        ], attributes: [
            'name' => 'nom', 'event_category_id' => 'catégorie', 'venue_id' => 'lieu', 'start_time' => 'heure de début', 'end_time' => 'fin prévue',
            'promoter_id' => 'promoteur', 'transport_lead_id' => 'chef de projet transport', 'company_id' => 'compagnie',
            'commission_rate' => 'commission', 'fee_rate' => 'frais de paiement',
        ]);

        if ($this->companyLocked() && (int) $this->company_id !== $this->event?->company_id) {
            throw ValidationException::withMessages(['company_id' => 'La compagnie ne peut plus être changée : l\'événement a été proposé ou accepté. Annulez-le et créez-en un nouveau pour une autre compagnie.']);
        }

        $startsAt = Carbon::parse("{$this->date} {$this->start_time}");
        $endsAt = Carbon::parse("{$this->date} {$this->end_time}");

        if ($endsAt->lte($startsAt)) {
            $endsAt->addDay();
        }

        $attributes = [
            'name' => $this->name,
            'description' => $this->description ?: null,
            'event_category_id' => $this->event_category_id,
            'venue_id' => $this->venue_id,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'doors_open_at' => $this->doors_time !== '' ? Carbon::parse("{$this->date} {$this->doors_time}") : null,
            'estimated_passes' => $this->estimated_passes !== '' ? (int) $this->estimated_passes : null,
            'promoter_id' => $this->promoter_id,
            'transport_lead_id' => $this->transport_lead_id,
            'company_id' => $this->company_id,
            'commission_rate' => $this->commission_rate,
            'fee_rate' => $this->fee_rate,
        ];

        if ($this->event === null) {
            $event = Event::query()->create($attributes + [
                'slug' => $this->uniqueSlug($startsAt),
                'status' => EventStatus::Draft,
                'channels' => [],
                'created_by' => auth()->id(),
            ]);

            if ($this->eventRequestId !== null) {
                EventRequest::query()
                    ->whereKey($this->eventRequestId)
                    ->where('status', EventRequestStatus::Submitted)
                    ->first()
                    ?->update([
                        'status' => EventRequestStatus::Accepted,
                        'event_id' => $event->id,
                        'reviewed_at' => now(),
                        'reviewed_by' => auth()->id(),
                    ]);
            }

            session()->flash('flash', 'Événement créé. Ajoutez maintenant les points d\'embarquement.');

            return $this->redirectRoute('admin.events.edit', ['event' => $event, 'etape' => 2]);
        }

        DB::transaction(function () use ($attributes, $startsAt): void {
            $dayShift = (int) $this->event->starts_at->copy()->startOfDay()->diffInDays($startsAt->copy()->startOfDay(), false);
            $this->event->update($attributes);

            // Les horaires des points suivent un changement de date de l'événement.
            if ($dayShift !== 0) {
                foreach ($this->event->boardingPoints as $point) {
                    $point->update([
                        'departure_at' => $point->departure_at->copy()->addDays($dayShift),
                        'return_departure_at' => $point->return_departure_at->copy()->addDays($dayShift),
                    ]);
                }
            }
        });

        $this->dispatch('event-updated');
        $this->notify('Informations enregistrées.');

        return null;
    }

    private function uniqueSlug(Carbon $startsAt): string
    {
        $base = Str::slug($this->name).'-'.$startsAt->format('Y-m-d');
        $slug = $base;
        $suffix = 2;

        while (Event::query()->withoutGlobalScopes()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    public function render(): View
    {
        return view('livewire.admin.events.information-step', [
            'categories' => EventCategory::query()
                ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $this->event?->event_category_id))
                ->orderBy('position')->orderBy('name')->pluck('name', 'id')->all(),
            'venues' => Venue::query()->orderBy('name')->pluck('name', 'id')->all(),
            'promoters' => Promoter::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'companies' => Company::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'transportLead' => $this->transport_lead_id === null ? null : User::query()->find($this->transport_lead_id),
            'companyLocked' => $this->companyLocked(),
            'hasOrders' => $this->event?->hasOrders() ?? false,
            'eventRequest' => $this->eventRequestId === null ? null : EventRequest::query()->with(['promoter', 'venue'])->find($this->eventRequestId),
        ]);
    }
}

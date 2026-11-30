<?php

namespace App\Livewire\Admin\Events;

use App\Enums\Offer;
use App\Enums\PassType;
use App\Enums\Permission;
use App\Livewire\Concerns\AuthorizesPermission;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventPrice;
use App\Services\ZoneResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Component;

/**
 * Étape 3 · Grille tarifaire (AD-03, RG-07) : prix par zone × offre × type de Pass, en FCFA hors frais.
 *
 * - Chaque zone utilisée doit avoir un prix aller-retour pour chaque offre active (AD-06).
 * - Un aller simple ou un retour simple coûte plus de la moitié de l'aller-retour, sans le dépasser.
 * - Un prix simple laissé vide : ce type de Pass n'est pas vendu pour cette zone et cette offre.
 */
class PricingStep extends Component
{
    use AuthorizesPermission;

    public Event $event;

    /** @var list<string> */
    public array $activeOffers = [];

    /** @var array<string, array<int|string, array<string, string>>> prix[type][zone][offre] */
    public array $prices = [];

    protected function permission(): Permission
    {
        return Permission::EventsManage;
    }

    public function mount(Event $event): void
    {
        $this->event = $event;
        $this->activeOffers = $event->offers()->get()->map(fn ($offer) => $offer->offer->value)->all();

        $existing = $event->prices()->get();
        $defaults = (array) config('eventtrans.events.default_price_grid');

        foreach (PassType::cases() as $type) {
            foreach (ZoneResolver::zones() as $zone) {
                foreach (Offer::cases() as $offer) {
                    $price = $existing->first(fn (EventPrice $price) => $price->pass_type === $type && $price->zone === $zone && $price->offer === $offer);

                    $this->prices[$type->value][$zone][$offer->value] = $existing->isEmpty()
                        ? (string) ($defaults[$type->value][$zone][$offer->value] ?? '')
                        : ($price === null ? '' : (string) $price->price);
                }
            }
        }

        if ($this->activeOffers === [] && $existing->isEmpty() && ($first = Offer::available()[0] ?? null) !== null) {
            $this->activeOffers = [$first->value];
        }
    }

    public function save(): void
    {
        $errors = [];

        try {
            $this->validate($this->rules(), [
                'activeOffers.required' => 'Activez au moins une offre.',
                'prices.*.*.*.integer' => ':attribute : saisissez un montant entier en FCFA, sans espace ni virgule.',
                'prices.*.*.*.min' => ':attribute : :min FCFA minimum.',
                'prices.*.*.*.max' => ':attribute : :max FCFA maximum.',
            ], $this->cellNames());
        } catch (ValidationException $exception) {
            $errors = array_map(fn (array $messages): string => $messages[0], $exception->errors());
        }

        // Toutes les erreurs en une fois : saisie invalide et montants incohérents entre eux.
        $errors += $this->gridErrors();

        // Une offre déjà vendue reste active : la retirer couperait les Pass vendus de leur capacité.
        $soldOffers = $this->event->orders()->distinct()->pluck('offer')->map(fn ($offer) => $offer instanceof Offer ? $offer->value : (string) $offer)->all();

        foreach (array_diff($soldOffers, $this->activeOffers) as $offer) {
            $errors['activeOffers'] = Offer::from($offer)->label().' a déjà des commandes : cette offre ne peut pas être désactivée. Laissez-la cochée.';
        }

        if ($errors !== []) {
            $count = count($errors);
            $this->notify("Grille non enregistrée : {$count} montant(s) à corriger, détail en haut de la grille.", 'danger');

            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function (): void {
            $before = $this->snapshot();

            $this->event->offers()->whereNotIn('offer', $this->activeOffers)->delete();

            foreach ($this->activeOffers as $offer) {
                $this->event->offers()->firstOrCreate(['offer' => $offer]);
            }

            $this->event->prices()->delete();

            foreach ($this->prices as $type => $zones) {
                foreach ($zones as $zone => $offers) {
                    foreach ($offers as $offer => $price) {
                        if ($price !== '' && in_array($offer, $this->activeOffers, true)) {
                            $this->event->prices()->create(['zone' => (int) $zone, 'offer' => $offer, 'pass_type' => $type, 'price' => (int) $price]);
                        }
                    }
                }
            }

            AuditLog::record('pricing_updated', $this->event, $before, $this->snapshot());
        });

        $this->event->unsetRelation('offers');
        $this->dispatch('event-updated');
        $this->notify('Grille tarifaire enregistrée.');
    }

    /**
     * Règles de saisie : seules les cases des offres actives sont contrôlées (les autres sont masquées et ignorées).
     *
     * @return array<string, list<string>>
     */
    private function rules(): array
    {
        $rules = [
            'activeOffers' => ['required', 'array', 'min:1'],
            'activeOffers.*' => ['in:'.implode(',', array_map(fn (Offer $offer): string => $offer->value, $this->selectableOffers()))],
        ];

        foreach (PassType::cases() as $type) {
            foreach (ZoneResolver::zones() as $zone) {
                foreach ($this->activeOffers as $offer) {
                    $rules["prices.{$type->value}.{$zone}.{$offer}"] = ['nullable', 'integer', 'min:100', 'max:1000000'];
                }
            }
        }

        return $rules;
    }

    /**
     * Offres cochables : celles activées par l'admin (Offres), plus celles déjà retenues pour cet événement.
     *
     * @return list<Offer>
     */
    private function selectableOffers(): array
    {
        $current = $this->event->offers()->pluck('offer')->map(fn ($offer) => $offer instanceof Offer ? $offer->value : (string) $offer)->all();

        return array_values(array_filter(Offer::ordered(), fn (Offer $offer): bool => $offer->isActive() || in_array($offer->value, $current, true)));
    }

    /**
     * Nom lisible de chaque case, repris dans les messages : « Aller simple · Zone 1 · Standard ».
     *
     * @return array<string, string>
     */
    private function cellNames(): array
    {
        $names = [];

        foreach (PassType::cases() as $type) {
            foreach (ZoneResolver::zones() as $zone) {
                foreach (Offer::cases() as $offer) {
                    $names["prices.{$type->value}.{$zone}.{$offer->value}"] = $this->cellName($type, $zone, $offer);
                }
            }
        }

        return $names;
    }

    private function cellName(PassType $type, int $zone, Offer $offer): string
    {
        return "{$type->label()} · Zone {$zone} · {$offer->label()}";
    }

    private function fcfa(int $amount): string
    {
        return number_format($amount, 0, ',', ' ').' FCFA';
    }

    /**
     * AD-06 et RG-07, avec un message par case en erreur qui donne le montant saisi et la fourchette attendue.
     * Une case dont la saisie n'est pas un montant est laissée au contrôle de format.
     *
     * @return array<string, string>
     */
    private function gridErrors(): array
    {
        $errors = [];
        $usedZones = $this->event->boardingPoints()->pluck('zone')->unique()->map(fn ($zone) => (int) $zone)->all();

        foreach ($this->activeOffers as $offerValue) {
            $offer = Offer::from($offerValue);

            foreach (ZoneResolver::zones() as $zone) {
                $roundTrip = $this->prices[PassType::RoundTrip->value][$zone][$offerValue] ?? '';

                if ($roundTrip === '' && in_array($zone, $usedZones, true)) {
                    $errors["prices.aller_retour.{$zone}.{$offerValue}"] = $this->cellName(PassType::RoundTrip, $zone, $offer)
                        .' : obligatoire, car un point d\'embarquement est en zone '.$zone.'.';
                }

                foreach ([PassType::Outbound, PassType::Return] as $simpleType) {
                    $simple = $this->prices[$simpleType->value][$zone][$offerValue] ?? '';

                    if ($simple === '' || ! ctype_digit($simple) || ($roundTrip !== '' && ! ctype_digit($roundTrip))) {
                        continue;
                    }

                    $cell = $this->cellName($simpleType, $zone, $offer);

                    if ($roundTrip === '') {
                        $errors["prices.{$simpleType->value}.{$zone}.{$offerValue}"] = "{$cell} : renseignez d'abord l'aller-retour de la zone {$zone} en {$offer->label()}, ou laissez cette case vide.";

                        continue;
                    }

                    $simpleAmount = (int) $simple;
                    $roundTripAmount = (int) $roundTrip;

                    if ($simpleAmount * 2 <= $roundTripAmount) {
                        $errors["prices.{$simpleType->value}.{$zone}.{$offerValue}"] = "{$cell} : {$this->fcfa($simpleAmount)} est trop bas. Il doit dépasser la moitié de l'aller-retour ({$this->fcfa($roundTripAmount)} ÷ 2 = {$this->fcfa(intdiv($roundTripAmount, 2))}) (RG-07).";
                    } elseif ($simpleAmount > $roundTripAmount) {
                        $errors["prices.{$simpleType->value}.{$zone}.{$offerValue}"] = "{$cell} : {$this->fcfa($simpleAmount)} dépasse l'aller-retour ({$this->fcfa($roundTripAmount)}). Un trajet simple ne peut pas coûter plus cher (RG-07).";
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            'offers' => $this->event->offers()->pluck('offer')->sort()->values()->all(),
            'prices' => $this->event->prices()->orderBy('pass_type')->orderBy('zone')->orderBy('offer')->get()
                ->map(fn (EventPrice $price): string => "{$price->pass_type->value}|Z{$price->zone}|{$price->offer->value}={$price->price}")
                ->all(),
        ];
    }

    public function render(): View
    {
        $usedZones = $this->event->boardingPoints()->reorder()->selectRaw('zone, count(*) as total')->groupBy('zone')->pluck('total', 'zone');

        return view('livewire.admin.events.pricing-step', [
            'offers' => $this->selectableOffers(),
            'passTypes' => PassType::cases(),
            'zones' => ZoneResolver::zones(),
            'usedZones' => $usedZones,
            'hasOrders' => $this->event->hasOrders(),
        ]);
    }
}

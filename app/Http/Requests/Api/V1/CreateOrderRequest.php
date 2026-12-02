<?php

namespace App\Http\Requests\Api\V1;

use App\Data\OrderLine;
use App\Enums\Offer;
use App\Enums\PassType;
use App\Rules\ValidPhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Commande (ou devis) : plusieurs lignes dans `items` (point, offre, type, quantité, arrêt), ou une seule ligne avec
 * les champs `boarding_point_id`, `offer`, `pass_type`, `quantity` (ancien format, toujours accepté).
 */
class CreateOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $max = (int) config('eventtrans.sales.max_passes_per_order');

        return [
            'event_id' => ['required', 'integer'],
            /** Lignes de la commande : plusieurs offres, types de Pass et points de montée (10 Pass au total au plus). */
            'items' => ['nullable', 'array', 'min:1', 'max:'.$max],
            'items.*.boarding_point_id' => ['required', 'integer'],
            'items.*.offer' => ['required', Rule::enum(Offer::class)],
            'items.*.pass_type' => ['required', Rule::enum(PassType::class)],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.$max],
            'items.*.boarding_stop_id' => ['nullable', 'integer'],
            // Ancien format à une ligne : obligatoire seulement sans `items`.
            'boarding_point_id' => ['required_without:items', 'nullable', 'integer'],
            'offer' => ['required_without:items', 'nullable', Rule::enum(Offer::class)],
            'pass_type' => ['required_without:items', 'nullable', Rule::enum(PassType::class)],
            'quantity' => ['required_without:items', 'nullable', 'integer', 'min:1', 'max:'.$max],
            'beneficiary_phone' => ['nullable', 'string', new ValidPhoneNumber],
            // Arrêt de montée facultatif sur le trajet du point (GET /events/{event}/boarding-points, `stops`).
            'boarding_stop_id' => ['nullable', 'integer'],
            // NF-14 : CGV et politique de confidentialité acceptées à l'achat (pas pour un simple devis).
            'accept_terms' => $this->routeIs('api.v1.orders.store') ? ['required', 'accepted'] : ['exclude'],
        ];
    }

    /**
     * Lignes demandées, quel que soit le format envoyé.
     *
     * @return list<OrderLine>
     */
    public function lines(): array
    {
        if ($this->filled('items')) {
            return array_values(array_map(fn (array $item): OrderLine => OrderLine::fromArray($item), (array) $this->input('items')));
        }

        return [OrderLine::fromArray([
            'boarding_point_id' => $this->integer('boarding_point_id'),
            'offer' => $this->string('offer')->toString(),
            'pass_type' => $this->string('pass_type')->toString(),
            'quantity' => $this->integer('quantity'),
            'boarding_stop_id' => $this->filled('boarding_stop_id') ? $this->integer('boarding_stop_id') : null,
        ])];
    }
}

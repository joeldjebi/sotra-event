<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\Offer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filtres facultatifs de la liste des événements (`GET /events`), combinables entre eux.
 */
class EventIndexRequest extends FormRequest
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
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:80'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'commune' => ['nullable', 'string', Rule::in(array_merge(array_keys((array) config('eventtrans.communes')), array_map('strtolower', array_keys((array) config('eventtrans.communes')))))],
            'venue_id' => ['nullable', 'integer'],
            'offer' => ['nullable', Rule::enum(Offer::class)],
            'max_price' => ['nullable', 'integer', 'min:0'],
            'featured' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array{category?: string|int|null, date_from?: string|null, date_to?: string|null, commune?: string|null, venue_id?: int|null, offer?: string|null, max_price?: int|null, featured?: bool|null}
     */
    public function filters(): array
    {
        return [
            'category' => $this->filled('category') ? $this->string('category')->toString() : null,
            'date_from' => $this->filled('date_from') ? $this->string('date_from')->toString() : null,
            'date_to' => $this->filled('date_to') ? $this->string('date_to')->toString() : null,
            'commune' => $this->filled('commune') ? $this->string('commune')->upper()->toString() : null,
            'venue_id' => $this->filled('venue_id') ? $this->integer('venue_id') : null,
            'offer' => $this->filled('offer') ? $this->string('offer')->toString() : null,
            'max_price' => $this->filled('max_price') ? $this->integer('max_price') : null,
            'featured' => $this->filled('featured') ? $this->boolean('featured') : null,
        ];
    }
}

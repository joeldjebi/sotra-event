<?php

namespace App\Models;

use App\Enums\BusCategory;
use App\Enums\BusFeature;
use App\Enums\BusStatus;
use App\Enums\BusType;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Database\Factories\BusFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bus d'une compagnie.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $depot_id
 * @property int|null $driver_id chauffeur habituel
 * @property int|null $conveyor_id convoyeur habituel
 * @property string $number
 * @property string $plate
 * @property int $capacity
 * @property BusCategory $category
 * @property BusType $type
 * @property list<string> $features codes BusFeature
 * @property string|null $brand
 * @property string|null $model
 * @property int|null $year
 * @property BusStatus $status
 * @property string|null $notes
 * @property-read Depot|null $depot
 * @property-read Staff|null $driver
 * @property-read Staff|null $conveyor
 */
#[Fillable(['company_id', 'depot_id', 'driver_id', 'conveyor_id', 'number', 'plate', 'capacity', 'category', 'type', 'features', 'brand', 'model', 'year', 'status', 'notes'])]
class Bus extends Model
{
    /** @use HasFactory<BusFactory> */
    use Auditable, BelongsToCompany, HasFactory;

    protected $table = 'buses';

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'category' => BusCategory::class,
            'type' => BusType::class,
            'features' => 'array',
            'year' => 'integer',
            'status' => BusStatus::class,
        ];
    }

    /**
     * Libellés des équipements déclarés, dans l'ordre de la liste.
     *
     * @return list<string>
     */
    public function featureLabels(): array
    {
        $features = $this->features ?? [];

        return array_values(array_map(
            fn (BusFeature $feature): string => $feature->label(),
            array_filter(BusFeature::cases(), fn (BusFeature $feature): bool => in_array($feature->value, $features, true)),
        ));
    }

    /**
     * Marque, modèle et année, quand ils sont renseignés : « Mercedes Citaro · 2019 ».
     */
    public function vehicleDescription(): ?string
    {
        $name = trim(($this->brand ?? '').' '.($this->model ?? ''));
        $parts = array_filter([$name, $this->year !== null ? (string) $this->year : null], fn (?string $part): bool => $part !== null && $part !== '');

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * @return BelongsTo<Depot, $this>
     */
    public function depot(): BelongsTo
    {
        return $this->belongsTo(Depot::class);
    }

    /**
     * Chauffeur habituel : il suit le bus quand le bus est affecté à un départ.
     *
     * @return BelongsTo<Staff, $this>
     */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'driver_id');
    }

    /**
     * Convoyeur habituel : il suit le bus quand le bus est affecté à un départ.
     *
     * @return BelongsTo<Staff, $this>
     */
    public function conveyor(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'conveyor_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Historique d'une affectation de mission : qui a mis quel bus, chauffeur, convoyeur ou terminal, et quand.
 * Les libellés sont figés au moment du changement (un bus renuméroté reste lisible dans l'historique).
 *
 * @property int $id
 * @property int $mission_id
 * @property string $field bus_id, driver_id, conveyor_id ou device_id
 * @property int|null $previous_id
 * @property int|null $new_id
 * @property string|null $previous_label
 * @property string|null $new_label
 * @property int|null $user_id
 * @property Carbon $created_at
 * @property-read Mission $mission
 * @property-read User|null $user
 */
#[Fillable(['mission_id', 'field', 'previous_id', 'new_id', 'previous_label', 'new_label', 'user_id', 'created_at'])]
class MissionAssignmentChange extends Model
{
    public const UPDATED_AT = null;

    public const FIELD_LABELS = ['bus_id' => 'Bus', 'driver_id' => 'Chauffeur', 'conveyor_id' => 'Convoyeur', 'device_id' => 'Terminal'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Mission, $this>
     */
    public function mission(): BelongsTo
    {
        return $this->belongsTo(Mission::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function fieldLabel(): string
    {
        return self::FIELD_LABELS[$this->field] ?? $this->field;
    }
}

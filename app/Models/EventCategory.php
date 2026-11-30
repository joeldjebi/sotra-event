<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Database\Factories\EventCategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Catégorie d'événement (concert, football, festival…), gérée par l'admin et filtrable dans les applications.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property int $position ordre d'affichage
 * @property bool $is_active une catégorie désactivée n'est plus proposée pour un nouvel événement
 */
#[Fillable(['name', 'slug', 'position', 'is_active'])]
class EventCategory extends Model
{
    /** @use HasFactory<EventCategoryFactory> */
    use Auditable, HasFactory;

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<Event, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }
}

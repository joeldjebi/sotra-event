<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Téléphone qui reçoit les notifications push : jeton Firebase Cloud Messaging d'une installation de l'app.
 *
 * @property int $id
 * @property string $owner_type
 * @property int $owner_id
 * @property string $token jeton FCM fourni par le téléphone
 * @property string $platform android ou ios
 * @property int|null $personal_access_token_id session de l'app (déconnexion : le téléphone ne reçoit plus rien)
 * @property Carbon|null $last_seen_at
 * @property-read Customer|Staff $owner
 */
#[Fillable(['owner_type', 'owner_id', 'token', 'platform', 'personal_access_token_id', 'last_seen_at'])]
class PushDevice extends Model
{
    public const PLATFORMS = ['android', 'ios'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Auth\AuthDocs;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\PushDevice;
use App\Models\Staff;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Téléphones qui reçoivent les notifications push (Firebase Cloud Messaging), pour l'app spectateur et l'app pro.
 */
#[Group(AuthDocs::ACCOUNT, AuthDocs::ACCOUNT_DESCRIPTION, weight: 1)]
class DeviceController extends Controller
{
    /**
     * Enregistrer le téléphone pour les notifications push.
     *
     * Après chaque connexion, puis à chaque nouveau jeton FCM (`onTokenRefresh` / `messaging:didReceiveRegistrationToken`).
     * `token` : jeton Firebase Cloud Messaging du téléphone ; `platform` : `android` ou `ios`. Un même jeton déjà
     * enregistré pour un autre compte (changement d'utilisateur sur le téléphone) passe au compte connecté. Le
     * téléphone ne reçoit plus rien après `POST /auth/logout`.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'min:20', 'max:512'],
            'platform' => ['required', Rule::in(PushDevice::PLATFORMS)],
        ]);

        $owner = $this->owner($request);
        // Session de l'app (jeton d'accès enregistré) : sa révocation retire le téléphone.
        $accessTokenId = $request->bearerToken() !== null ? PersonalAccessToken::findToken($request->bearerToken())?->getKey() : null;

        $device = PushDevice::query()->updateOrCreate(['token' => $validated['token']], [
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
            'platform' => $validated['platform'],
            'personal_access_token_id' => $accessTokenId,
            'last_seen_at' => now(),
        ]);

        return response()->json(['data' => ['registered' => true, 'platform' => $device->platform]], $device->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Ne plus recevoir de notifications push sur ce téléphone.
     *
     * `token` : le jeton FCM enregistré par `POST /me/devices`. Inutile avant une déconnexion : `POST /auth/logout`
     * retire déjà le téléphone.
     */
    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate(['token' => ['required', 'string', 'max:512']]);
        $owner = $this->owner($request);

        PushDevice::query()->where('token', $validated['token'])
            ->where('owner_type', $owner->getMorphClass())->where('owner_id', $owner->getKey())
            ->delete();

        return response()->json(['data' => ['registered' => false]]);
    }

    private function owner(Request $request): Customer|Staff
    {
        $user = $request->user('sanctum');
        abort_unless($user instanceof Customer || $user instanceof Staff, 403);

        return $user;
    }
}

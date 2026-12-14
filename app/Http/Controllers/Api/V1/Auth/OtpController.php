<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\OtpAudience;
use App\Exceptions\ApiException;
use App\Http\Controllers\Api\V1\Auth\Concerns\IssuesAccessTokens;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CompleteRegistrationRequest;
use App\Http\Requests\Api\V1\RequestOtpRequest;
use App\Http\Requests\Api\V1\VerifyOtpRequest;
use App\Models\Customer;
use App\Models\Staff;
use App\Services\OtpService;
use App\Services\RegistrationTokens;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Codes SMS (inscription, mot de passe oublié) et déconnexion des trois applications mobiles.
 * La connexion habituelle se fait par téléphone + mot de passe (PasswordController).
 */
class OtpController extends Controller
{
    use IssuesAccessTokens;

    public function __construct(private readonly OtpService $otp) {}

    /**
     * Register / login OTP — 1. Envoyer le code.
     *
     * Première étape de la connexion par code (`POST /auth/verify`) : spectateurs (`audience: customer`) et personnel
     * de l'app pro (`audience: staff`, convoyeurs et techniciens enregistrés par leur compagnie). Sert aussi à
     * l'inscription avec mot de passe (`POST /auth/register`) et au mot de passe oublié du spectateur.
     *
     * Succès : **202** `code: OTP_SENT`, `message` à afficher (« Code envoyé par SMS au 07 58 75 46 62… »).
     * Personnel refusé : **404** `STAFF_NOT_FOUND` (numéro enregistré par aucune compagnie), **403** `STAFF_DISABLED`
     * (compte désactivé), **403** `STAFF_NO_APP_ACCESS` (chauffeur). **429** `OTP_RESEND_TOO_SOON` (attendre
     * `retry_after` secondes), **503** `SMS_NOT_SENT` (réessayer).
     *
     * @unauthenticated
     */
    #[Group(AuthDocs::OTP, AuthDocs::OTP_DESCRIPTION, weight: AuthDocs::OTP_WEIGHT)]
    public function send(RequestOtpRequest $request): JsonResponse
    {
        $phone = $request->phone();
        $audience = $request->audience();

        // Personnel : seul un membre créé par sa compagnie, actif et qui a accès à l'app pro reçoit un code.
        if ($audience === OtpAudience::Staff) {
            $this->ensureStaffCanSignIn($this->findStaff($phone));
        }

        $this->otp->send($phone, $audience, $request->ip());
        $minutes = (int) config('eventtrans.otp.ttl_minutes');

        return response()->json([
            'message' => "Code envoyé par SMS au {$phone->national()}. Il est valable {$minutes} minutes.",
            /** `OTP_SENT` : le code est parti, afficher l'écran de saisie du code. */
            'code' => 'OTP_SENT',
            'data' => [
                /** Numéro auquel le code a été envoyé, à afficher (« Code envoyé au 07 58 75 46 62 »). */
                'phone' => $phone->national(),
                'expires_in' => $minutes * 60,
                'resend_in' => (int) config('eventtrans.otp.resend_cooldown_seconds'),
            ],
        ], 202);
    }

    /**
     * Personnel de l'app pro : un message précis pour chaque refus (numéro inconnu, compte désactivé, chauffeur).
     */
    private function ensureStaffCanSignIn(?Staff $staff): Staff
    {
        if ($staff === null) {
            throw new ApiException('Ce numéro n\'est enregistré par aucune compagnie. Demandez à votre compagnie de vous ajouter (espace compagnie, « Chauffeurs & convoyeurs »).', 'STAFF_NOT_FOUND', 404);
        }

        if (! $staff->is_active) {
            throw new ApiException('Votre compte a été désactivé par votre compagnie. Contactez votre exploitation.', 'STAFF_DISABLED', 403);
        }

        if (! $staff->role->canSignIn()) {
            throw new ApiException('L\'app pro est réservée aux convoyeurs et aux techniciens : votre fonction ('.mb_strtolower($staff->role->label()).') n\'y a pas accès.', 'STAFF_NO_APP_ACCESS', 403);
        }

        return $staff;
    }

    /**
     * Register / login OTP — 2. Vérifier le code.
     *
     * Après `POST /auth/otp` (audience `customer`). Tester `data.status` :
     *
     * - `logged_in` : spectateur déjà inscrit, il est **connecté** (`token`, `user`) → ouvrir l'accueil.
     * - `registration_required` : nouveau numéro (ou compte sans nom), **aucun compte n'est encore créé** ni connecté.
     *   Garder `registration_token` (valable `registration_expires_in` secondes, une seule fois) → ouvrir l'écran
     *   « Mes informations », puis `POST /auth/register/complete`.
     *
     * Personnel (convoyeur, technicien) : `audience: staff`, même code SMS, **sans mot de passe** → `status: logged_in`
     * avec le jeton de l'app pro (capacité `conveyor` ou `tech`). Refus : 404 `STAFF_NOT_FOUND`, 403 `STAFF_DISABLED`,
     * 403 `STAFF_NO_APP_ACCESS`. Code : 422 `OTP_INVALID` (avec `remaining_attempts`), `OTP_EXPIRED`, `OTP_NOT_FOUND`.
     *
     * @unauthenticated
     */
    #[Group(AuthDocs::OTP, AuthDocs::OTP_DESCRIPTION, weight: AuthDocs::OTP_WEIGHT)]
    public function verify(VerifyOtpRequest $request, RegistrationTokens $registrations): JsonResponse
    {
        $phone = $request->phone();

        // Personnel : connexion par code SMS uniquement (aucun mot de passe).
        if ($request->audience() === OtpAudience::Staff) {
            $staff = $this->ensureStaffCanSignIn($this->findStaff($phone));
            $this->otp->verify($phone, OtpAudience::Staff, $request->string('code')->toString());

            return $this->staffToken($staff, $request->string('device_name')->toString());
        }

        $this->otp->verify($phone, OtpAudience::Customer, $request->string('code')->toString());

        $customer = Customer::query()->where('phone', $phone->e164)->first();

        if ($customer !== null && $customer->hasCompletedProfile()) {
            return $this->customerToken($customer, $request->string('device_name')->toString());
        }

        return response()->json([
            'data' => [
                /** `registration_required` : numéro vérifié, compte à créer avec `POST /auth/register/complete`. */
                'status' => 'registration_required',
                /** Jeton d'inscription, à renvoyer à `POST /auth/register/complete`. Ce n'est pas un jeton de connexion. */
                'registration_token' => $registrations->issue($phone),
                /** Validité du jeton d'inscription en secondes : au-delà, recommencer à `POST /auth/otp`. */
                'registration_expires_in' => RegistrationTokens::TTL_MINUTES * 60,
                /** Numéro vérifié, au format international. */
                'phone' => $phone->e164,
            ],
        ]);
    }

    /**
     * Register / login OTP — 3. Enregistrer mes informations (nouveau spectateur).
     *
     * Après `POST /auth/verify` qui a répondu `registration_required`. Crée le compte avec le prénom, le nom et
     * l'e-mail facultatif, puis **connecte automatiquement** le spectateur : même réponse qu'une connexion
     * (`status: logged_in`, `token`, `user`). Jeton d'inscription inconnu, déjà utilisé ou expiré :
     * 422 `REGISTRATION_EXPIRED`, recommencer à `POST /auth/otp`.
     *
     * @unauthenticated
     */
    #[Group(AuthDocs::OTP, AuthDocs::OTP_DESCRIPTION, weight: AuthDocs::OTP_WEIGHT)]
    public function completeRegistration(CompleteRegistrationRequest $request, RegistrationTokens $registrations): JsonResponse
    {
        $phone = $registrations->consume($request->string('registration_token')->toString());

        if ($phone === null) {
            throw new ApiException('Votre inscription a expiré. Recommencez avec un nouveau code.', 'REGISTRATION_EXPIRED', 422);
        }

        $customer = Customer::query()->firstOrCreate(['phone' => $phone]);
        $customer->forceFill([
            'first_name' => $request->string('first_name')->trim()->toString(),
            'last_name' => $request->string('last_name')->trim()->toString(),
            'email' => $request->filled('email') ? $request->string('email')->trim()->lower()->toString() : null,
        ])->save();

        return $this->customerToken($customer, $request->string('device_name')->toString(), $customer->wasRecentlyCreated);
    }

    /**
     * Logout (révoque le jeton de l'appareil).
     */
    #[Group(AuthDocs::ACCOUNT, AuthDocs::ACCOUNT_DESCRIPTION, weight: 1)]
    public function logout(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');

        if ($user instanceof Customer || $user instanceof Staff) {
            $user->currentAccessToken()->delete();
        }

        return response()->json(['message' => 'Déconnecté.']);
    }
}

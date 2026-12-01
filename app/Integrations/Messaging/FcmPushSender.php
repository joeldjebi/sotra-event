<?php

namespace App\Integrations\Messaging;

use App\Contracts\PushSender;
use App\Models\Customer;
use App\Models\OutboundMessage;
use App\Models\PushDevice;
use App\Models\Staff;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Notifications push par Firebase Cloud Messaging (API HTTP v1), vers tous les téléphones enregistrés du
 * destinataire (POST /me/devices) : app spectateur et app pro, Android et iOS.
 *
 * Authentification OAuth 2 par le compte de service Firebase (FIREBASE_SERVICE_ACCOUNT_PATH) : jeton d'accès
 * mis en cache une cinquantaine de minutes. Un jeton de téléphone que Firebase déclare invalide ou désinstallé
 * est supprimé. Chaque envoi laisse une trace (outbound_messages : sent, no_device ou failed) ; une panne de
 * Firebase ne lève pas d'exception, pour ne jamais interrompre une étape de mission ou un paiement.
 */
class FcmPushSender implements PushSender
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function __construct(
        private readonly string $serviceAccountPath,
        private readonly ?string $projectId = null,
    ) {}

    public static function fromConfig(): self
    {
        $path = (string) config('services.firebase.service_account_path');

        return new self(
            $path !== '' && ! str_starts_with($path, '/') ? base_path($path) : $path,
            config('services.firebase.project_id') ?: null,
        );
    }

    public function send(Customer $customer, string $title, string $body, array $data = []): void
    {
        $this->deliver($customer, 'customer:'.$customer->id, $title, $body, $data);
    }

    public function sendToStaff(Staff $staff, string $title, string $body, array $data = []): void
    {
        $this->deliver($staff, 'staff:'.$staff->id, $title, $body, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function deliver(Customer|Staff $owner, string $recipient, string $title, string $body, array $data): void
    {
        $devices = PushDevice::query()->where('owner_type', $owner->getMorphClass())->where('owner_id', $owner->getKey())->get();
        $delivered = 0;
        $error = null;

        if ($devices->isNotEmpty()) {
            try {
                [$projectId, $accessToken] = $this->credentials();

                foreach ($devices as $device) {
                    $response = Http::withToken($accessToken)->acceptJson()->timeout(10)
                        ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", ['message' => $this->message($device, $title, $body, $data)]);

                    if ($response->successful()) {
                        $delivered++;
                        $device->forceFill(['last_seen_at' => now()])->saveQuietly();

                        continue;
                    }

                    $error = $this->errorCode($response);

                    // Application désinstallée ou jeton périmé : le téléphone est retiré.
                    if ($this->isDeadToken($response)) {
                        $device->delete();
                    } else {
                        Log::warning('[Push FCM] envoi refusé', ['recipient' => $recipient, 'status' => $response->status(), 'code' => $error]);
                    }
                }
            } catch (ConnectionException|RuntimeException $exception) {
                $error = $exception instanceof ConnectionException ? 'connexion impossible à Firebase' : $exception->getMessage();
                Log::error('[Push FCM] '.$error, ['recipient' => $recipient]);
            }
        }

        OutboundMessage::query()->create([
            'channel' => 'push',
            'recipient' => $recipient,
            'template' => $title,
            'body' => $body,
            'meta' => $data + ['delivery' => ['devices' => $devices->count(), 'delivered' => $delivered, 'error' => $error]],
            'driver' => 'fcm',
            'status' => match (true) {
                $devices->isEmpty() => 'no_device',
                $delivered > 0 => 'sent',
                default => 'failed',
            },
        ]);
    }

    /**
     * Message FCM : notification affichée par le système, données pour l'app (toutes en texte, exigence de FCM),
     * priorité haute (étapes du trajet, alertes de panne) et son.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function message(PushDevice $device, string $title, string $body, array $data): array
    {
        $strings = [];

        foreach ($data as $key => $value) {
            if ($value === null) {
                continue;
            }

            $strings[(string) $key] = match (true) {
                is_bool($value) => $value ? '1' : '0',
                is_scalar($value) => (string) $value,
                default => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            };
        }

        return [
            'token' => $device->token,
            'notification' => ['title' => $title, 'body' => $body],
            'data' => $strings,
            'android' => ['priority' => 'high', 'notification' => ['sound' => 'default']],
            'apns' => ['headers' => ['apns-priority' => '10'], 'payload' => ['aps' => ['sound' => 'default']]],
        ];
    }

    /**
     * Identifiant du projet et jeton d'accès OAuth 2 (assertion JWT signée par la clé du compte de service).
     *
     * @return array{0: string, 1: string}
     */
    private function credentials(): array
    {
        if ($this->serviceAccountPath === '' || ! is_file($this->serviceAccountPath)) {
            throw new RuntimeException('compte de service Firebase introuvable (FIREBASE_SERVICE_ACCOUNT_PATH)');
        }

        $account = json_decode((string) file_get_contents($this->serviceAccountPath), true);

        if (! is_array($account) || empty($account['client_email']) || empty($account['private_key'])) {
            throw new RuntimeException('compte de service Firebase invalide');
        }

        $projectId = $this->projectId ?? (string) ($account['project_id'] ?? '');

        if ($projectId === '') {
            throw new RuntimeException('identifiant du projet Firebase manquant');
        }

        $accessToken = Cache::remember('fcm:access-token:'.sha1((string) $account['client_email']), now()->addMinutes(50), function () use ($account): string {
            $now = time();
            $tokenUri = (string) ($account['token_uri'] ?? 'https://oauth2.googleapis.com/token');
            $response = Http::asForm()->timeout(10)->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $this->jwt([
                    'iss' => $account['client_email'], 'scope' => self::SCOPE, 'aud' => $tokenUri, 'iat' => $now, 'exp' => $now + 3600,
                ], (string) $account['private_key']),
            ]);

            if (! $response->successful() || ! is_string($response->json('access_token'))) {
                throw new RuntimeException('authentification Firebase refusée ('.$response->status().')');
            }

            return $response->json('access_token');
        });

        return [$projectId, $accessToken];
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function jwt(array $claims, string $privateKey): string
    {
        $segments = [$this->base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])), $this->base64Url((string) json_encode($claims))];

        if (! openssl_sign(implode('.', $segments), $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('signature de l’assertion Firebase impossible');
        }

        return implode('.', [...$segments, $this->base64Url($signature)]);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function errorCode(Response $response): string
    {
        foreach ((array) $response->json('error.details') as $detail) {
            if (is_array($detail) && isset($detail['errorCode'])) {
                return (string) $detail['errorCode'];
            }
        }

        return (string) ($response->json('error.status') ?? $response->status());
    }

    /**
     * Jeton désinstallé (UNREGISTERED, 404) ou mal formé : il ne servira plus jamais.
     */
    private function isDeadToken(Response $response): bool
    {
        $code = $this->errorCode($response);

        return $code === 'UNREGISTERED' || $response->status() === 404
            || ($code === 'INVALID_ARGUMENT' && str_contains((string) $response->json('error.message'), 'registration token'));
    }
}

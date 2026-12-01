<?php

namespace App\Services\Sales;

use App\Models\Pass;
use SodiumException;

/**
 * Jeton signé encodé dans le QR du Pass (NF-01) : vérifiable hors ligne par l'app convoyeur
 * avec la seule clé publique. Format : « ET1.<charge utile base64url>.<signature Ed25519 base64url> ».
 *
 * La charge utile est volontairement courte (QR lisible) : p = id du Pass, e = événement, b = point,
 * o = offre, t = type, v = version (incrémentée à chaque transfert : l'ancien QR devient invalide, RG-04),
 * w = 1 pour le QR fixe d'Apple Wallet.
 *
 * QR tournant (NF-02) : « <jeton>.<horodatage unix>.<code> », où le code est le TOTP (RFC 6238, HMAC-SHA1,
 * 8 chiffres, période de 30 s) du secret propre au Pass, calculé à cet horodatage. L'app spectateur et Google
 * Wallet le recalculent hors ligne : une capture d'écran n'est plus valable passé environ une minute.
 */
class PassTokenService
{
    private const PREFIX = 'ET1';

    /**
     * @param  bool  $wallet  QR fixe d'Apple Wallet (accepté en orange quand le QR tournant est exigé)
     */
    public function sign(Pass $pass, bool $wallet = false): string
    {
        $payload = self::base64UrlEncode((string) json_encode([
            'p' => $pass->id,
            'e' => $pass->event_id,
            'b' => $pass->boarding_point_id,
            'o' => $pass->offer->value,
            't' => $pass->pass_type->value,
            'v' => $pass->token_version,
        ] + ($wallet ? ['w' => 1] : [])));

        $signature = sodium_crypto_sign_detached(self::PREFIX.'.'.$payload, $this->secretKey());

        return self::PREFIX.'.'.$payload.'.'.self::base64UrlEncode($signature);
    }

    /**
     * Vérifie la signature et renvoie la charge utile, ou null si le jeton est falsifié ou mal formé.
     *
     * @return array{p: int, e: int, b: int, o: string, t: string, v: int, w?: int}|null
     */
    public function verify(string $token): ?array
    {
        $parts = explode('.', $token);

        if (count($parts) !== 3 || $parts[0] !== self::PREFIX) {
            return null;
        }

        $signature = self::base64UrlDecode($parts[2]);

        try {
            if ($signature === '' || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
                || ! sodium_crypto_sign_verify_detached($signature, $parts[0].'.'.$parts[1], $this->publicKey())) {
                return null;
            }
        } catch (SodiumException) {
            return null;
        }

        $payload = json_decode(self::base64UrlDecode($parts[1]), true);

        return is_array($payload) && isset($payload['p'], $payload['e'], $payload['b'], $payload['o'], $payload['t'], $payload['v'])
            ? $payload
            : null;
    }

    /**
     * Sépare un QR lu en jeton signé et partie tournante (horodatage, code) ; null pour un QR fixe.
     *
     * @return array{token: string, timestamp: int|null, code: string|null}
     */
    public static function split(string $input): array
    {
        $parts = explode('.', $input);

        if (count($parts) === 5 && ctype_digit($parts[3]) && ctype_digit($parts[4])) {
            return ['token' => implode('.', array_slice($parts, 0, 3)), 'timestamp' => (int) $parts[3], 'code' => $parts[4]];
        }

        return ['token' => $input, 'timestamp' => null, 'code' => null];
    }

    /**
     * QR tournant à afficher à l'instant donné (sert au site et aux tests ; l'app le calcule elle-même).
     */
    public function rotating(Pass $pass, ?int $timestamp = null): string
    {
        $timestamp ??= now()->getTimestamp();

        return $this->sign($pass).'.'.$timestamp.'.'.self::totp((string) $pass->qr_secret, intdiv($timestamp, self::period()));
    }

    /**
     * Code tournant valable : bon code pour l'horodatage annoncé, et horodatage proche de l'heure du scan
     * (une période de tolérance de part et d'autre).
     */
    public function rotationIsValid(Pass $pass, int $timestamp, string $code, int $scannedAt): bool
    {
        $period = self::period();
        $tolerance = (int) config('eventtrans.qr.tolerance_periods');

        if ($pass->qr_secret === null || abs(intdiv($timestamp, $period) - intdiv($scannedAt, $period)) > $tolerance) {
            return false;
        }

        $counter = intdiv($timestamp, $period);

        foreach ([$counter, $counter - 1, $counter + 1] as $candidate) {
            if (hash_equals(self::totp($pass->qr_secret, $candidate), $code)) {
                return true;
            }
        }

        return false;
    }

    /**
     * TOTP RFC 6238 (HMAC-SHA1, troncature dynamique) sur le secret hexadécimal du Pass.
     */
    public static function totp(string $secretHex, int $counter): string
    {
        $digits = (int) config('eventtrans.qr.digits');
        $hash = hash_hmac('sha1', pack('J', $counter), (string) hex2bin($secretHex), true);
        $offset = ord($hash[19]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24) | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8) | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    public static function period(): int
    {
        return (int) config('eventtrans.qr.period');
    }

    /**
     * Clé publique (base64) à embarquer dans l'app convoyeur pour la vérification hors ligne.
     */
    public function publicKeyBase64(): string
    {
        return base64_encode($this->publicKey());
    }

    private function publicKey(): string
    {
        return sodium_crypto_sign_publickey($this->keyPair());
    }

    private function secretKey(): string
    {
        return sodium_crypto_sign_secretkey($this->keyPair());
    }

    private function keyPair(): string
    {
        $configured = config('eventtrans.pass_signing.secret_key');

        if (is_string($configured) && $configured !== '') {
            $secret = base64_decode($configured, true);

            return sodium_crypto_sign_keypair_from_secretkey_and_publickey($secret, sodium_crypto_sign_publickey_from_secretkey($secret));
        }

        // Repli : paire déterministe dérivée de APP_KEY (stable tant que la clé d'application ne change pas).
        $seed = hash('sha256', 'eventtrans-pass-signing|'.config('app.key'), true);

        return sodium_crypto_sign_seed_keypair($seed);
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}

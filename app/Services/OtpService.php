<?php

namespace App\Services;

use App\Contracts\SmsSender;
use App\Enums\OtpAudience;
use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\OtpCode;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Émission et vérification des codes de connexion à usage unique.
 *
 * Code à 6 chiffres, valable 5 min, 5 essais, haché en base, renvoi limité (config eventtrans.otp).
 *
 * Code passe-partout (OTP_MASTER_CODE) : accepté uniquement pour les numéros de test listés dans OTP_MASTER_PHONES ;
 * pour ces numéros, aucun SMS n'est envoyé ni délai de renvoi imposé. Chaque connexion par ce code est tracée (journal et audit).
 */
class OtpService
{
    public function __construct(private readonly SmsSender $sms) {}

    public function send(PhoneNumber $phone, OtpAudience $audience, ?string $ipAddress = null): void
    {
        $master = $this->isMasterPhone($phone);
        $latest = $this->latest($phone, $audience);
        $cooldown = (int) config('eventtrans.otp.resend_cooldown_seconds');

        // Numéro de test partagé par plusieurs testeurs : pas de délai entre deux demandes.
        if (! $master && $latest !== null && $latest->consumed_at === null && $latest->created_at->diffInSeconds(now()) < $cooldown) {
            $remaining = $this->secondsBeforeResend($phone, $audience);

            throw new ApiException(
                "Un code vient d'être envoyé. Vous pourrez en demander un nouveau dans {$remaining} s.",
                'OTP_RESEND_TOO_SOON',
                429,
                ['retry_after' => $remaining],
            );
        }

        $code = $master ? (string) config('eventtrans.otp.master_code') : $this->generateCode();

        DB::transaction(function () use ($phone, $audience, $code, $ipAddress): void {
            OtpCode::query()
                ->where('phone', $phone->e164)
                ->where('audience', $audience)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            OtpCode::query()->create([
                'phone' => $phone->e164,
                'audience' => $audience,
                'code_hash' => $this->hash($code),
                'expires_at' => now()->addMinutes((int) config('eventtrans.otp.ttl_minutes')),
                'ip_address' => $ipAddress,
            ]);
        });

        // Numéro de test : pas de SMS, le code passe-partout sert de code.
        if ($master) {
            Log::info('OTP : numéro de test, SMS non envoyé (code passe-partout)', ['phone' => $phone->e164, 'audience' => $audience->value]);

            return;
        }

        $sms = $this->sms->send($phone, sprintf(
            '%s : votre code de connexion est %s. Il expire dans %d minutes. Ne le partagez avec personne.',
            config('eventtrans.sms.sender_name'),
            $code,
            (int) config('eventtrans.otp.ttl_minutes'),
        ));

        // SMS non parti : le code est retiré pour que le spectateur puisse redemander tout de suite.
        if ($sms->failed()) {
            OtpCode::query()->where('phone', $phone->e164)->where('audience', $audience)->whereNull('consumed_at')->update(['consumed_at' => now()]);

            throw new ApiException('Le SMS n\'a pas pu être envoyé. Réessayez dans un instant.', 'SMS_NOT_SENT', 503);
        }
    }

    /**
     * Vérifie le code et le consomme. Lève une ApiException avec un code d'erreur stable sinon.
     */
    public function verify(PhoneNumber $phone, OtpAudience $audience, string $code): void
    {
        if ($this->isMasterPhone($phone) && hash_equals((string) config('eventtrans.otp.master_code'), $code)) {
            OtpCode::query()->where('phone', $phone->e164)->where('audience', $audience)->whereNull('consumed_at')->update(['consumed_at' => now()]);
            Log::warning('Connexion par code passe-partout', ['phone' => $phone->e164, 'audience' => $audience->value, 'ip' => request()->ip()]);
            AuditLog::record('otp_master_code_used', null, [], ['phone' => $phone->e164, 'audience' => $audience->value]);

            return;
        }

        // L'échec est levé hors de la transaction pour que l'incrément du compteur d'essais soit conservé.
        // Renvoie null si le code est bon, sinon le nombre d'essais restants.
        $remainingAttempts = DB::transaction(function () use ($phone, $audience, $code): ?int {
            $otp = OtpCode::query()
                ->where('phone', $phone->e164)
                ->where('audience', $audience)
                ->whereNull('consumed_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($otp === null) {
                throw new ApiException('Aucun code en cours pour ce numéro (jamais demandé ou déjà utilisé). Demandez un nouveau code.', 'OTP_NOT_FOUND');
            }

            if ($otp->isExpired()) {
                throw new ApiException('Ce code a expiré (il est valable '.(int) config('eventtrans.otp.ttl_minutes').' minutes). Demandez un nouveau code.', 'OTP_EXPIRED');
            }

            if ($otp->attempts >= (int) config('eventtrans.otp.max_attempts')) {
                throw new ApiException('Trop d\'essais incorrects pour ce code. Demandez un nouveau code.', 'OTP_TOO_MANY_ATTEMPTS', 429);
            }

            if (! hash_equals($otp->code_hash, $this->hash($code))) {
                $otp->increment('attempts');

                return max(0, (int) config('eventtrans.otp.max_attempts') - $otp->attempts);
            }

            $otp->update(['consumed_at' => now()]);

            return null;
        });

        if ($remainingAttempts !== null) {
            throw new ApiException(
                $remainingAttempts > 0
                    ? "Code incorrect. Il vous reste {$remainingAttempts} essai(s)."
                    : 'Code incorrect. Plus aucun essai pour ce code : demandez un nouveau code.',
                'OTP_INVALID',
                422,
                ['remaining_attempts' => $remainingAttempts],
            );
        }
    }

    /**
     * Numéro de test autorisé à utiliser le code passe-partout (code configuré et numéro listé).
     */
    public function isMasterPhone(PhoneNumber $phone): bool
    {
        $code = (string) config('eventtrans.otp.master_code');

        if ($code === '' || preg_match('/^\d{'.(int) config('eventtrans.otp.length').'}$/', $code) !== 1) {
            return false;
        }

        foreach ((array) config('eventtrans.otp.master_phones') as $listed) {
            if (PhoneNumber::isValid((string) $listed) && PhoneNumber::parse((string) $listed)->e164 === $phone->e164) {
                return true;
            }
        }

        return false;
    }

    private function latest(PhoneNumber $phone, OtpAudience $audience): ?OtpCode
    {
        return OtpCode::query()
            ->where('phone', $phone->e164)
            ->where('audience', $audience)
            ->latest('id')
            ->first();
    }

    private function generateCode(): string
    {
        $length = (int) config('eventtrans.otp.length');

        return str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    /**
     * Secondes à attendre avant de pouvoir redemander un code (0 : possible tout de suite).
     */
    public function secondsBeforeResend(PhoneNumber $phone, OtpAudience $audience): int
    {
        $latest = $this->latest($phone, $audience);

        if ($latest === null || $latest->consumed_at !== null) {
            return 0;
        }

        $elapsed = (int) floor($latest->created_at->diffInSeconds(now()));

        return max(0, (int) config('eventtrans.otp.resend_cooldown_seconds') - $elapsed);
    }
}

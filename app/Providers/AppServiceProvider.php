<?php

namespace App\Providers;

use App\Contracts\PaymentGateway;
use App\Contracts\PushSender;
use App\Contracts\SmsSender;
use App\Contracts\WhatsAppSender;
use App\Enums\Role;
use App\Integrations\Messaging\FcmPushSender;
use App\Integrations\Messaging\LogPushSender;
use App\Integrations\Messaging\LogWhatsAppSender;
use App\Integrations\Payment\FakeAggregator;
use App\Integrations\Payment\FineoPayAggregator;
use App\Integrations\Sms\LogSmsSender;
use App\Integrations\Sms\MtargetSmsSender;
use App\Models\User;
use App\Services\OtpService;
use App\Support\PhoneNumber;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PaymentGateway::class, fn (): PaymentGateway => match (config('eventtrans.drivers.payment')) {
            'fake' => new FakeAggregator,
            'fineopay' => new FineoPayAggregator,
            default => throw new InvalidArgumentException('Pilote de paiement inconnu : '.config('eventtrans.drivers.payment')),
        });

        $this->app->bind(WhatsAppSender::class, fn (): WhatsAppSender => match (config('eventtrans.drivers.whatsapp')) {
            'log' => new LogWhatsAppSender,
            default => throw new InvalidArgumentException('Pilote WhatsApp inconnu : '.config('eventtrans.drivers.whatsapp')),
        });

        $this->app->bind(PushSender::class, fn (): PushSender => match (config('eventtrans.drivers.push')) {
            'log' => new LogPushSender,
            'fcm' => FcmPushSender::fromConfig(),
            default => throw new InvalidArgumentException('Pilote push inconnu : '.config('eventtrans.drivers.push')),
        });

        $this->app->bind(SmsSender::class, function (): SmsSender {
            return match (config('eventtrans.drivers.sms')) {
                'log' => new LogSmsSender,
                'mtarget' => MtargetSmsSender::fromConfig(),
                default => throw new InvalidArgumentException('Pilote SMS inconnu : '.config('eventtrans.drivers.sms')),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::before(fn (User $user): ?bool => $user->hasRole(Role::SuperAdmin->value) ? true : null);

        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User) {
                $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
            }
        });

        // HTTPS partout en production (NF-03).
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }

        Password::defaults(fn (): Password => Password::min(12)->letters()->numbers());

        $this->configureRateLimiting();
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('otp-send', function (Request $request): array {
            $phone = PhoneNumber::isValid((string) $request->input('phone'))
                ? PhoneNumber::parse((string) $request->input('phone'))->e164
                : (string) $request->input('phone');

            // Numéro de test des stores (code passe-partout, aucun SMS) : partagé par plusieurs testeurs, il n'a pas
            // de limite par numéro ; la limite par adresse IP reste.
            $isTestPhone = PhoneNumber::isValid((string) $request->input('phone'))
                && app(OtpService::class)->isMasterPhone(PhoneNumber::parse((string) $request->input('phone')));

            return [
                $isTestPhone ? Limit::none() : Limit::perMinutes(10, 3)->by('otp-send-phone:'.$phone),
                Limit::perHour(20)->by('otp-send-ip:'.$request->ip()),
            ];
        });

        // Limite globale de l'API (NF-03) : par compte authentifié, sinon par adresse IP. Large pour les IP
        // partagées des opérateurs mobiles (NAT) ; les routes sensibles ont leur propre limite plus stricte.
        RateLimiter::for('api', fn (Request $request): Limit => $request->user('sanctum')
            ? Limit::perMinute(300)->by('api-user:'.$request->user('sanctum')->getMorphClass().':'.$request->user('sanctum')->getAuthIdentifier())
            // Sans connexion, par adresse IP : assez haut pour les opérateurs mobiles qui font sortir des milliers
            // d'abonnés par la même adresse (CGNAT) ; le catalogue public est servi depuis le cache.
            : Limit::perMinute((int) config('eventtrans.performance.public_rate_per_ip'))->by('api-ip:'.$request->ip()));

        // Connexion par mot de passe : 5 essais par minute pour un numéro, 30 par adresse IP.
        RateLimiter::for('login', function (Request $request): array {
            $phone = PhoneNumber::isValid((string) $request->input('phone'))
                ? PhoneNumber::parse((string) $request->input('phone'))->e164
                : (string) $request->input('phone');

            return [
                Limit::perMinute(5)->by('login-phone:'.$phone),
                Limit::perMinute(30)->by('login-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('otp-verify', fn (Request $request): Limit => Limit::perMinute(10)->by('otp-verify-ip:'.$request->ip()));
    }
}

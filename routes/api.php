<?php

use App\Enums\TokenAbility;
use App\Http\Controllers\Api\V1\Auth\OtpController;
use App\Http\Controllers\Api\V1\Auth\PasswordController;
use App\Http\Controllers\Api\V1\Customer\AccountDeletionController;
use App\Http\Controllers\Api\V1\Customer\CategoryController;
use App\Http\Controllers\Api\V1\Customer\EventController;
use App\Http\Controllers\Api\V1\Customer\FeedbackController;
use App\Http\Controllers\Api\V1\Customer\OrderController;
use App\Http\Controllers\Api\V1\Customer\PassController;
use App\Http\Controllers\Api\V1\Customer\ProfileController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\Staff\BreakdownController;
use App\Http\Controllers\Api\V1\Staff\MissionController;
use App\Http\Controllers\Api\V1\Staff\ScanController;
use App\Http\Controllers\Api\V1\Tech\TechController;
use App\Http\Controllers\Api\V1\Webhooks\InboundSmsController;
use App\Http\Controllers\Api\V1\Webhooks\PaymentWebhookController;
use Illuminate\Support\Facades\Route;

/*
| API ACCES TRANS v1 : applications spectateur, convoyeur et service technique.
| Préfixe /api/v1. Documentation OpenAPI générée par Scramble sur /docs/api.
*/
Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('health', HealthController::class)->middleware('throttle:60,1,health')->name('health');

    Route::prefix('auth')->name('auth.')->group(function () {
        // Ordre repris dans la documentation : inscription ou connexion par code SMS d'abord.
        Route::post('otp', [OtpController::class, 'send'])->middleware('throttle:otp-send')->name('otp');
        Route::post('verify', [OtpController::class, 'verify'])->middleware('throttle:otp-verify')->name('verify');
        Route::post('register/complete', [OtpController::class, 'completeRegistration'])->middleware('throttle:otp-verify')->name('register.complete');
        Route::post('login', [PasswordController::class, 'login'])->middleware('throttle:login')->name('login');
        Route::post('register', [PasswordController::class, 'register'])->middleware('throttle:otp-verify')->name('register');
        Route::post('password/reset', [PasswordController::class, 'reset'])->middleware('throttle:otp-verify')->name('password.reset');
        Route::post('password', [PasswordController::class, 'change'])->middleware(['auth:sanctum', 'throttle:10,1,password.change'])->name('password.change');
        Route::post('logout', [OtpController::class, 'logout'])->middleware('auth:sanctum')->name('logout');
    });

    Route::middleware(['auth:sanctum', 'customer.active'])->group(function () {
        Route::get('me', MeController::class)->name('me');
        // Notifications push (FCM) : app spectateur et app pro.
        Route::post('me/devices', [DeviceController::class, 'store'])->middleware('throttle:30,1,me.devices.store')->name('me.devices.store');
        Route::delete('me/devices', [DeviceController::class, 'destroy'])->middleware('throttle:30,1,me.devices.destroy')->name('me.devices.destroy');
    });

    // Catalogue public (SP-01 à SP-05)
    Route::get('categories', [CategoryController::class, 'index'])->middleware('cache.public')->name('categories.index');
    Route::get('events', [EventController::class, 'index'])->middleware('cache.public')->name('events.index');
    Route::get('events/{event}', [EventController::class, 'show'])->whereNumber('event')->middleware('cache.public')->name('events.show');
    Route::get('events/{event}/boarding-points', [EventController::class, 'boardingPoints'])->whereNumber('event')->middleware('cache.public')->name('events.boarding-points');
    Route::get('events/{event}/offers', [EventController::class, 'offers'])->whereNumber('event')->middleware('cache.public')->name('events.offers');

    // Spectateur connecté
    Route::middleware(['auth:sanctum', 'abilities:'.TokenAbility::Customer->value, 'customer.active'])->group(function () {
        Route::post('orders', [OrderController::class, 'store'])->middleware('throttle:30,1,orders.store')->name('orders.store');
        // Ordre du menu « Processus de paiement » de la documentation : étapes 1, 2, 4, puis annexes.
        Route::post('orders/{order}/pay', [OrderController::class, 'pay'])->middleware('throttle:10,1,orders.pay')->name('orders.pay');
        Route::get('orders/{order}/payment-status', [OrderController::class, 'paymentStatus'])->middleware('throttle:40,1,orders.payment-status')->name('orders.payment-status');
        Route::get('orders/{order}', [OrderController::class, 'show'])->name('orders.show');
        // Devis (rubrique « Commandes », après le processus de paiement dans la documentation).
        Route::post('orders/quote', [OrderController::class, 'quote'])->name('orders.quote');

        Route::get('me/passes', [PassController::class, 'index'])->name('passes.index');
        Route::get('passes/{pass}', [PassController::class, 'show'])->name('passes.show');
        Route::post('passes/{pass}/transfer', [PassController::class, 'transfer'])->middleware('throttle:10,1,passes.transfer')->name('passes.transfer');
        Route::post('passes/{pass}/share', [PassController::class, 'share'])->middleware('throttle:10,1,passes.share')->name('passes.share');
        Route::delete('passes/{pass}/share', [PassController::class, 'unshare'])->middleware('throttle:10,1,passes.unshare')->name('passes.unshare');
        Route::put('passes/{pass}/stop', [PassController::class, 'chooseStop'])->middleware('throttle:20,1,passes.stop')->name('passes.stop');
        Route::get('passes/{pass}/trip', [PassController::class, 'trip'])->name('passes.trip');
        Route::post('passes/{pass}/cancel', [PassController::class, 'cancel'])->middleware('throttle:10,1,passes.cancel')->name('passes.cancel');
        Route::post('passes/{pass}/review', [FeedbackController::class, 'review'])->middleware('throttle:10,1,passes.review')->name('passes.review');
        Route::post('passes/{pass}/complaints', [FeedbackController::class, 'complain'])->middleware('throttle:10,1,passes.complaints')->name('passes.complaints');
        Route::get('me/complaints', [FeedbackController::class, 'complaints'])->name('complaints.index');
        Route::put('me/profile', [ProfileController::class, 'update'])->middleware('throttle:20,1,me.profile')->name('me.profile');
        Route::delete('me', AccountDeletionController::class)->middleware('throttle:5,1,me.destroy')->name('me.destroy');
    });

    // Annexe du paiement (après les étapes dans la documentation).
    Route::get('payment-methods', [OrderController::class, 'paymentMethods'])->middleware('cache.public')->name('payment-methods');

    // App convoyeur (CV-01 à CV-19) : missions, manifeste hors ligne, scans, positions.
    Route::middleware(['auth:sanctum', 'abilities:'.TokenAbility::Conveyor->value, 'staff.password', 'staff.device'])->group(function () {
        Route::get('me/missions', [MissionController::class, 'index'])->name('missions.index');
        Route::get('missions/{mission}/manifest', [MissionController::class, 'manifest'])->name('missions.manifest');
        Route::get('missions/{mission}/boarding', [MissionController::class, 'boarding'])->name('missions.boarding');
        Route::post('missions/{mission}/leave-depot', [MissionController::class, 'leaveDepot'])->name('missions.leave-depot');
        Route::post('missions/{mission}/at-stop', [MissionController::class, 'atStop'])->name('missions.at-stop');
        Route::post('missions/{mission}/boarding-started', [MissionController::class, 'boardingStarted'])->name('missions.boarding-started');
        Route::post('missions/{mission}/depart', [MissionController::class, 'depart'])->name('missions.depart');
        Route::post('missions/{mission}/arrive', [MissionController::class, 'arrive'])->name('missions.arrive');
        Route::post('missions/{mission}/positions', [MissionController::class, 'positions'])->middleware('throttle:120,1,missions.positions')->name('missions.positions');
        Route::post('scans', [ScanController::class, 'store'])->middleware('throttle:240,1,scans.store')->name('scans.store');
        Route::post('scans/sync', [ScanController::class, 'sync'])->middleware('throttle:60,1,scans.sync')->name('scans.sync');
        Route::post('breakdowns', [BreakdownController::class, 'store'])->middleware('throttle:20,1,breakdowns.store')->name('breakdowns.store');
    });

    // App service technique (ST-01 à ST-16)
    Route::prefix('tech')->name('tech.')->middleware(['auth:sanctum', 'abilities:'.TokenAbility::Tech->value, 'staff.password', 'staff.device'])->group(function () {
        Route::get('team', [TechController::class, 'team'])->name('team');
        Route::patch('team', [TechController::class, 'updateTeam'])->name('team.update');
        Route::post('position', [TechController::class, 'position'])->middleware('throttle:120,1,position')->name('position');
        Route::get('alerts', [TechController::class, 'alerts'])->name('alerts');
        Route::post('alerts/{alert}/take', [TechController::class, 'take'])->whereNumber('alert')->name('alerts.take');
        Route::get('reserve-buses', [TechController::class, 'reserveBuses'])->name('reserve-buses');
        Route::get('interventions', [TechController::class, 'history'])->name('interventions.index');
        Route::get('interventions/{intervention}', [TechController::class, 'show'])->name('interventions.show');
        Route::post('interventions/{intervention}/steps', [TechController::class, 'step'])->name('interventions.step');
        Route::post('interventions/{intervention}/close', [TechController::class, 'close'])->name('interventions.close');
    });

    // Passerelle SMS : alerte panne en mode dégradé (CV-19)
    Route::post('sms/inbound', InboundSmsController::class)->middleware('throttle:60,1,sms.inbound')->name('sms.inbound');

    // Agrégateur de paiement (PA-02)
    Route::post('payments/webhook/{provider}', PaymentWebhookController::class)->middleware('throttle:120,1,payments.webhook')->name('payments.webhook');
});

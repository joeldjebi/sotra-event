<?php

use App\Enums\StaffRole;
use App\Integrations\Messaging\FcmPushSender;
use App\Models\Customer;
use App\Models\OutboundMessage;
use App\Models\PushDevice;
use App\Models\Staff;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

const FCM_SEND = 'https://fcm.googleapis.com/v1/projects/acces-trans-test/messages:send';

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $privateKey);
    $this->accountPath = tempnam(sys_get_temp_dir(), 'firebase').'.json';
    file_put_contents($this->accountPath, json_encode([
        'type' => 'service_account', 'project_id' => 'acces-trans-test', 'client_email' => 'push@acces-trans-test.iam.gserviceaccount.com',
        'private_key' => $privateKey, 'token_uri' => 'https://oauth2.googleapis.com/token',
    ]));
    $this->sender = new FcmPushSender($this->accountPath);
    $this->customer = Customer::factory()->create();
});

afterEach(fn () => @unlink($this->accountPath));

function registerDevice(Customer|Staff $owner, string $token, string $platform = 'android'): PushDevice
{
    return PushDevice::query()->create(['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'token' => $token, 'platform' => $platform]);
}

it('enregistre le téléphone du spectateur ; le même téléphone passe au compte qui s\'y connecte', function () {
    $fcm = str_repeat('fcm-token-', 10);
    Sanctum::actingAs($this->customer, ['customer']);

    $this->postJson('/api/v1/me/devices', ['token' => $fcm, 'platform' => 'android'])->assertCreated()->assertJsonPath('data.registered', true);
    $this->postJson('/api/v1/me/devices', ['token' => $fcm, 'platform' => 'android'])->assertOk();
    $this->postJson('/api/v1/me/devices', ['token' => 'court', 'platform' => 'windows'])->assertUnprocessable()->assertJsonValidationErrors(['token', 'platform']);

    $conveyor = Staff::factory()->role(StaffRole::Conveyor)->create();
    Sanctum::actingAs($conveyor, ['conveyor']);
    $this->postJson('/api/v1/me/devices', ['token' => $fcm, 'platform' => 'ios'])->assertOk();

    expect(PushDevice::query()->sole())->owner_type->toBe($conveyor->getMorphClass())->platform->toBe('ios')
        ->and($this->customer->pushDevices()->count())->toBe(0);
});

it('ne notifie plus un téléphone après la déconnexion de l\'app pro', function () {
    $conveyor = Staff::factory()->role(StaffRole::Conveyor)->create();
    $headers = ['Authorization' => 'Bearer '.$conveyor->createToken('PDA', ['conveyor'])->plainTextToken];

    $this->postJson('/api/v1/me/devices', ['token' => str_repeat('pda-token-', 5), 'platform' => 'android'], $headers)->assertCreated();
    expect($conveyor->pushDevices()->count())->toBe(1);

    $this->postJson('/api/v1/auth/logout', [], $headers)->assertOk();
    expect(PushDevice::query()->count())->toBe(0);
});

it('retire un téléphone à la demande', function () {
    Sanctum::actingAs($this->customer, ['customer']);
    registerDevice($this->customer, str_repeat('a', 40));

    $this->deleteJson('/api/v1/me/devices', ['token' => str_repeat('a', 40)])->assertOk()->assertJsonPath('data.registered', false);
    expect(PushDevice::query()->count())->toBe(0);
});

it('envoie par Firebase à chaque téléphone, en texte, et retire les jetons désinstallés', function () {
    registerDevice($this->customer, 'jeton-android-valide-0000000000');
    registerDevice($this->customer, 'jeton-ios-desinstalle-00000000', 'ios');

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3599]),
        FCM_SEND => function (Request $request) {
            return str_contains($request->body(), 'desinstalle')
                ? Http::response(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']]]], 404)
                : Http::response(['name' => 'projects/acces-trans-test/messages/1']);
        },
    ]);

    $this->sender->send($this->customer, 'Bus au point d\'embarquement', 'Votre bus est arrivé.', ['type' => 'trip_step', 'codes' => ['ET-2612-0001-YOP'], 'mission_id' => 12, 'eta' => null]);
    $this->sender->send($this->customer, 'Départ du bus', 'Votre bus est parti.', ['type' => 'trip_step']);

    $message = OutboundMessage::query()->where('template', 'Bus au point d\'embarquement')->sole();
    expect($message->status)->toBe('sent')->and($message->driver)->toBe('fcm')
        ->and($message->meta['delivery'])->toEqual(['devices' => 2, 'delivered' => 1, 'error' => 'UNREGISTERED'])
        ->and($message->meta['type'])->toBe('trip_step')
        ->and(PushDevice::query()->pluck('platform')->all())->toBe(['android']);

    Http::assertSent(fn (Request $request) => $request->url() === FCM_SEND
        && $request->hasHeader('Authorization', 'Bearer ya29.test')
        && $request['message']['token'] === 'jeton-android-valide-0000000000'
        && $request['message']['notification']['title'] === 'Bus au point d\'embarquement'
        && $request['message']['data'] === ['type' => 'trip_step', 'codes' => '["ET-2612-0001-YOP"]', 'mission_id' => '12']
        && $request['message']['android']['priority'] === 'high');

    // Jeton d'accès OAuth mis en cache : une seule authentification pour les deux envois.
    Http::assertSentCount(1 + 2 + 1);
});

it('trace un destinataire sans téléphone et une panne de Firebase sans interrompre l\'appelant', function () {
    Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test']), FCM_SEND => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503)]);

    $this->sender->send($this->customer, 'Titre', 'Sans téléphone');
    expect(OutboundMessage::query()->latest('id')->first()->status)->toBe('no_device');
    Http::assertNothingSent();

    registerDevice($this->customer, 'jeton-android-valide-0000000000');
    $this->sender->send($this->customer, 'Titre', 'Firebase indisponible');

    expect(OutboundMessage::query()->latest('id')->first())->status->toBe('failed')
        ->and(PushDevice::query()->count())->toBe(1);
});

it('alerte le technicien sur son téléphone', function () {
    $tech = Staff::factory()->role(StaffRole::Technician)->create();
    registerDevice($tech, 'jeton-tech-android-00000000000');
    Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test']), FCM_SEND => Http::response(['name' => 'ok'])]);

    $this->sender->sendToStaff($tech, 'Panne urgente · passagers à bord', 'Bus 27 · Moteur · 12 passagers', ['alert_id' => 5, 'sound' => 'urgent']);

    expect(OutboundMessage::query()->where('recipient', 'staff:'.$tech->id)->sole()->status)->toBe('sent');
});

it('envoie une notification de test depuis la ligne de commande', function () {
    config(['eventtrans.drivers.push' => 'log']);
    $this->customer->update(['phone' => '+2250700000123']);

    $this->artisan('push:test', ['phone' => '0700000123'])->assertSuccessful();
    $this->artisan('push:test', ['phone' => '0700000999'])->assertFailed();
});

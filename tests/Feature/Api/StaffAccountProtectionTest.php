<?php

use App\Enums\StaffRole;
use App\Models\Customer;
use App\Models\Staff;
use Laravel\Sanctum\Sanctum;

/**
 * Un convoyeur ou un technicien n'existe que s'il a été créé par sa compagnie : l'API ne fait que le connecter,
 * et un spectateur ne peut jamais obtenir l'accès de l'app pro.
 */
beforeEach(function () {
    config(['eventtrans.otp.master_phones' => ['0700000077', '0707080839'], 'eventtrans.otp.master_code' => '424242']);
});

it('ne crée jamais de convoyeur par l\'API : un numéro inconnu est refusé, même avec le code maître', function () {
    $this->postJson('/api/v1/auth/otp', ['phone' => '0700000077', 'audience' => 'staff'])
        ->assertNotFound()
        ->assertJsonPath('code', 'STAFF_NOT_FOUND');

    $this->postJson('/api/v1/auth/verify', ['phone' => '0700000077', 'audience' => 'staff', 'code' => '424242', 'device_name' => 'PDA'])
        ->assertNotFound()
        ->assertJsonPath('code', 'STAFF_NOT_FOUND');

    expect(Staff::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('ne transforme jamais un spectateur en convoyeur', function () {
    $customer = Customer::factory()->create(['phone' => '+2250707080839', 'first_name' => 'Awa', 'last_name' => 'Koné']);

    // Avec « staff », un spectateur sans fiche de personnel est refusé (code maître compris).
    $this->postJson('/api/v1/auth/verify', ['phone' => '0707080839', 'audience' => 'staff', 'code' => '424242', 'device_name' => 'iPhone'])
        ->assertNotFound()
        ->assertJsonPath('code', 'STAFF_NOT_FOUND');

    // Connecté comme spectateur, son jeton ne donne accès à aucun appel de l'app pro.
    $token = $this->postJson('/api/v1/auth/verify', ['phone' => '0707080839', 'audience' => 'customer', 'code' => '424242', 'device_name' => 'iPhone'])
        ->assertOk()
        ->assertJsonPath('data.abilities', ['customer'])
        ->json('data.token');
    app('auth')->forgetGuards();

    foreach (['/api/v1/me/missions', '/api/v1/tech/alerts'] as $proRoute) {
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson($proRoute)->assertForbidden();
    }

    $this->withHeader('Authorization', 'Bearer '.$token)->postJson('/api/v1/scans', ['mission_id' => 1, 'input' => 'x', 'client_uuid' => (string) Str::uuid()])->assertForbidden();

    expect(Staff::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and($customer->fresh()->tokens()->first()->abilities)->toBe(['customer']);
});

it('ne laisse pas un jeton spectateur atteindre l\'app pro, même pour le numéro d\'un convoyeur', function () {
    $staff = Staff::factory()->role(StaffRole::Conveyor)->create(['phone' => '+2250707080839']);
    $customer = Customer::factory()->create(['phone' => '+2250707080839']);

    Sanctum::actingAs($customer, ['customer']);
    $this->getJson('/api/v1/me/missions')->assertForbidden();

    // Le convoyeur, lui, passe par « staff » et reçoit le jeton de l'app pro.
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/auth/verify', ['phone' => '0707080839', 'audience' => 'staff', 'code' => '424242', 'device_name' => 'PDA'])
        ->assertOk()
        ->assertJsonPath('data.abilities', ['conveyor'])
        ->assertJsonPath('data.user.id', $staff->id);
});

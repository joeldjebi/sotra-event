<?php

use App\Enums\StaffRole;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Staff;

beforeEach(function () {
    config(['eventtrans.otp.master_phones' => ['0700000001'], 'eventtrans.otp.master_code' => '019999']);
});

it('prépare un compte de test qui se connecte aux deux apps avec le code passe-partout, sans SMS', function () {
    $company = Company::factory()->create(['slug' => 'sotra']);
    Company::factory()->create();

    $this->artisan('store-review:accounts', ['--company' => 'sotra'])->assertSuccessful();
    // Rejouer ne crée pas de doublon.
    $this->artisan('store-review:accounts', ['--company' => 'sotra'])->assertSuccessful();

    expect(Customer::query()->where('phone', '+2250700000001')->count())->toBe(1)
        ->and(Staff::query()->withoutGlobalScopes()->where('phone', '+2250700000001')->sole())
        ->company_id->toBe($company->id)
        ->role->toBe(StaffRole::Conveyor);

    foreach (['customer' => 'customer', 'staff' => 'conveyor'] as $audience => $ability) {
        $this->postJson('/api/v1/auth/otp', ['phone' => '07 00 00 00 01', 'audience' => $audience])->assertStatus(202);
        $this->postJson('/api/v1/auth/verify', ['phone' => '0700000001', 'audience' => $audience, 'code' => '019999', 'device_name' => 'Store review'])
            ->assertOk()
            ->assertJsonPath('data.status', 'logged_in')
            ->assertJsonPath('data.abilities', [$ability]);
    }
});

it('refuse sans code passe-partout configuré ou sans compagnie désignée', function () {
    Company::factory()->count(2)->create();

    $this->artisan('store-review:accounts')->assertFailed();

    config(['eventtrans.otp.master_code' => null]);
    $this->artisan('store-review:accounts', ['--company' => Company::query()->first()->slug])->assertFailed();

    expect(Customer::query()->count())->toBe(0);
});

it('laisse plusieurs testeurs demander un code pour le numéro de test, sans délai ni limite par numéro', function () {
    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/v1/auth/otp', ['phone' => '0700000001', 'audience' => 'customer'])->assertStatus(202);
    }

    // Un numéro ordinaire garde son délai de renvoi et sa limite.
    $this->postJson('/api/v1/auth/otp', ['phone' => '0707080839', 'audience' => 'customer'])->assertStatus(202);
    $this->postJson('/api/v1/auth/otp', ['phone' => '0707080839', 'audience' => 'customer'])
        ->assertStatus(429)
        ->assertJsonPath('code', 'OTP_RESEND_TOO_SOON');
});

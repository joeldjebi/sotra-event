<?php

use App\Livewire\Site\PassesIndex;
use App\Livewire\Site\PassShow;
use App\Models\Customer;
use App\Models\Pass;
use App\Models\SmsMessage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

beforeEach(function () {
    $this->event = eventOnSale(seats: 10);
    $this->pass = paidOrder($this->event, 1)->passes->first()->fresh();
    $this->owner = $this->pass->holder;
    $this->owner->update(['first_name' => 'Awa', 'last_name' => 'Koné']);
});

it('partage un Pass sans le retirer au détenteur et prévient la personne, même sans compte', function () {
    Sanctum::actingAs($this->owner, ['customer']);

    $this->postJson("/api/v1/passes/{$this->pass->code}/share", ['phone' => '05 55 55 55 55'])
        ->assertOk()
        ->assertJsonPath('data.ownership', 'owner')
        ->assertJsonPath('data.sharing.shared', true)
        ->assertJsonPath('data.sharing.shared_with.phone', '+2250555555555');

    $recipient = Customer::query()->where('phone', '+2250555555555')->sole();

    expect($this->pass->fresh()->holder_id)->toBe($this->owner->id)
        ->and($this->pass->fresh()->shared_with_id)->toBe($recipient->id)
        ->and(SmsMessage::query()->where('to', '+2250555555555')->value('body'))->toContain('Awa Koné partage avec vous')->toContain('app ACCES TRANS');

    // Le détenteur le garde dans ses Pass.
    $this->getJson('/api/v1/me/passes')->assertJsonPath('data.0.code', $this->pass->code);
});

it('fait apparaître le Pass partagé chez la personne quand elle se connecte avec ce numéro', function () {
    Sanctum::actingAs($this->owner, ['customer']);
    $this->postJson("/api/v1/passes/{$this->pass->code}/share", ['phone' => '0555555555'])->assertOk();

    // Connexion plus tard avec le même numéro : même compte, créé au partage.
    $recipient = Customer::query()->where('phone', '+2250555555555')->sole();
    Sanctum::actingAs($recipient, ['customer']);

    $this->getJson('/api/v1/me/passes')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.code', $this->pass->code)
        ->assertJsonPath('data.0.ownership', 'shared_with_me')
        ->assertJsonPath('data.0.sharing.shared_by.name', 'Awa Koné')
        ->assertJsonPath('data.0.transferable', false)
        ->assertJsonPath('data.0.cancellation.allowed', false)
        ->assertJsonPath('data.0.qr_token', fn ($token) => is_string($token) && $token !== '');

    $this->getJson("/api/v1/passes/{$this->pass->code}")->assertOk();
    $this->getJson("/api/v1/passes/{$this->pass->code}/trip")->assertOk();
    $this->postJson("/api/v1/passes/{$this->pass->code}/share", ['phone' => '0707070707'])->assertForbidden();
    $this->postJson("/api/v1/passes/{$this->pass->code}/cancel")->assertForbidden()->assertJsonPath('code', 'PASS_NOT_OWNED');
    $this->postJson("/api/v1/passes/{$this->pass->code}/transfer", ['phone' => '0707070707'])->assertForbidden()->assertJsonPath('code', 'PASS_NOT_OWNED');
});

it('arrête le partage et retire le Pass de la liste de la personne', function () {
    Sanctum::actingAs($this->owner, ['customer']);
    $this->postJson("/api/v1/passes/{$this->pass->code}/share", ['phone' => '0555555555'])->assertOk();
    $this->deleteJson("/api/v1/passes/{$this->pass->code}/share")->assertOk()->assertJsonPath('data.sharing.shared', false);

    Sanctum::actingAs(Customer::query()->where('phone', '+2250555555555')->sole(), ['customer']);
    $this->getJson('/api/v1/me/passes')->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/passes/{$this->pass->code}")->assertNotFound();
});

it('refuse de partager avec soi-même et met fin au partage quand le Pass est offert', function () {
    Sanctum::actingAs($this->owner, ['customer']);

    $this->postJson("/api/v1/passes/{$this->pass->code}/share", ['phone' => $this->owner->phone])
        ->assertStatus(422)->assertJsonPath('code', 'PASS_SAME_HOLDER');

    $this->postJson("/api/v1/passes/{$this->pass->code}/share", ['phone' => '0555555555'])->assertOk();
    $this->postJson("/api/v1/passes/{$this->pass->code}/transfer", ['phone' => '0101010101'])->assertOk();

    expect($this->pass->fresh()->shared_with_id)->toBeNull();
});

it('partage depuis le site et affiche le Pass chez la personne', function () {
    $this->actingAs($this->owner, 'customer');

    Livewire::test(PassShow::class, ['pass' => $this->pass])
        ->assertSee('Partager')
        ->set('sharePhone', '0555555555')
        ->call('share')
        ->assertHasNoErrors()
        ->assertSee('Partagé avec');

    $recipient = Customer::query()->where('phone', '+2250555555555')->sole();
    $this->actingAs($recipient, 'customer');

    Livewire::test(PassesIndex::class)->assertSee($this->pass->code)->assertSee('Partagé par Awa Koné');
    Livewire::test(PassShow::class, ['pass' => Pass::query()->find($this->pass->id)])
        ->assertSee('Pass partagé')
        ->assertSee('partage ce Pass avec vous')
        ->assertDontSee('Annuler mon Pass');
});

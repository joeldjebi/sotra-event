<?php

use App\Actions\Passes\TransferPass;
use App\Enums\PassStatus;
use App\Enums\RefundReason;
use App\Livewire\Site\PassesIndex;
use App\Models\Customer;
use App\Services\Finance\RefundService;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

beforeEach(function () {
    $this->event = eventOnSale(seats: 20);
    $order = paidOrder($this->event, 4);
    $this->me = $order->customer;
    [$this->upcoming, $this->used, $this->transferred, $this->cancelled] = $order->passes->values()->all();

    $this->used->update(['status' => PassStatus::Completed]);
    $this->friend = Customer::factory()->create(['first_name' => 'Ibou', 'last_name' => 'Traoré']);
    app(TransferPass::class)->handle($this->transferred->fresh(), $this->me, $this->friend->phone);
    app(RefundService::class)->cancel($this->cancelled->fresh(), RefundReason::Customer);
});

it('met dans l\'historique tous les Pass achetés, chacun avec son statut ; « à venir » garde les utilisables', function () {
    Sanctum::actingAs($this->me, ['customer']);

    $this->getJson('/api/v1/me/passes')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.code', $this->upcoming->code)
        ->assertJsonPath('data.0.history.reason', null);

    $history = collect($this->getJson('/api/v1/me/passes?status=history')->assertOk()->json('data'))->keyBy('code');

    // Historique = tous ses achats : le Pass encore valide y est aussi, sans motif (« Valide »).
    expect($history->keys()->sort()->values()->all())->toBe(collect([$this->upcoming->code, $this->used->code, $this->transferred->code, $this->cancelled->code])->sort()->values()->all())
        ->and($history[$this->upcoming->code]['history']['reason'])->toBeNull()
        ->and($history[$this->upcoming->code]['status_label'])->toBe('Valide')
        ->and($history[$this->used->code]['history']['reason'])->toBe('used')
        ->and($history[$this->cancelled->code]['history']['reason'])->toBe('refunded')
        ->and($history[$this->transferred->code]['history'])->toMatchArray(['reason' => 'transferred', 'reason_label' => 'Transféré'])
        ->and($history[$this->transferred->code]['history']['transferred_to'])->toBe(['name' => 'Ibou Traoré', 'phone' => $this->friend->phone])
        ->and($history[$this->transferred->code]['qr_token'])->toBeNull();

    // « past » reste accepté ; une valeur inconnue est refusée.
    $this->getJson('/api/v1/me/passes?status=past')->assertOk()->assertJsonCount(4, 'data');
    $this->getJson('/api/v1/me/passes?status=autre')->assertUnprocessable();
});

it('met le Pass reçu dans les Pass à venir de son nouveau détenteur, et les Pass d\'un événement terminé dans l\'historique', function () {
    Sanctum::actingAs($this->friend, ['customer']);
    $this->getJson('/api/v1/me/passes')->assertJsonPath('data.0.code', $this->transferred->code)->assertJsonPath('data.0.history.reason', null);

    $this->travelTo($this->event->ends_at->copy()->addHour());
    Sanctum::actingAs($this->me, ['customer']);

    $this->getJson('/api/v1/me/passes')->assertJsonCount(0, 'data');
    $history = collect($this->getJson('/api/v1/me/passes?status=history')->json('data'))->keyBy('code');
    expect($history[$this->upcoming->code]['history']['reason'])->toBe('event_ended');
});

it('montre l\'historique sur le site', function () {
    $this->actingAs($this->me, 'customer');

    Livewire::test(PassesIndex::class)->assertSee($this->upcoming->code)->assertDontSee($this->used->code)
        ->set('period', 'passes')->assertSee($this->used->code)->assertSee($this->transferred->code)->assertSee($this->upcoming->code);
});

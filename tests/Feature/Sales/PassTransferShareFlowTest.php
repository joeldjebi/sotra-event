<?php

use App\Actions\Orders\CreateOrder;
use App\Actions\Payments\ApplyPaymentResult;
use App\Actions\Payments\InitiatePayment;
use App\Enums\Direction;
use App\Enums\Offer;
use App\Enums\PassStatus;
use App\Enums\PassType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SalesChannel;
use App\Enums\StaffRole;
use App\Livewire\Site\PassesIndex;
use App\Models\Customer;
use App\Models\Mission;
use App\Models\Pass;
use App\Models\Staff;
use App\Services\Operations\MissionPlanner;
use App\Services\Sales\PassNotifier;
use App\Services\Sales\PassTokenService;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * Parcours complet « Offrir » et « Partager » par l'API : qui voit quel Pass, qui peut s'en servir.
 */
function buyFor(Customer $buyer, $event, ?string $beneficiary = null): Pass
{
    $order = app(CreateOrder::class)->handle($buyer, $event, $event->boardingPoints->first()->id, Offer::Standard, PassType::RoundTrip, 1, SalesChannel::App, $beneficiary);
    $payment = app(InitiatePayment::class)->handle($order, PaymentMethod::Wave, $buyer->phone)['payment'];
    app(ApplyPaymentResult::class)->handle($payment, PaymentStatus::Succeeded);

    return $order->passes()->sole();
}

/**
 * @return list<string>
 */
function myPassCodes(Customer $customer, string $status = ''): array
{
    Sanctum::actingAs($customer, ['customer']);

    return collect(test()->getJson('/api/v1/me/passes'.($status ? "?status={$status}" : ''))->assertOk()->json('data'))->pluck('code')->all();
}

beforeEach(function () {
    $this->event = eventOnSale(seats: 10);
    $this->awa = Customer::factory()->create(['phone' => '+2250707080839', 'first_name' => 'Awa', 'last_name' => 'Koné']);
    $this->ibou = Customer::factory()->create(['phone' => '+2250505050505', 'first_name' => 'Ibou', 'last_name' => 'Traoré']);
    $this->yao = Customer::factory()->create(['phone' => '+2250101010101', 'first_name' => 'Yao', 'last_name' => 'Kouassi']);
});

it('acheté pour quelqu\'un : l\'acheteur le voit toujours dans ses Pass, sans QR, et ne peut ni l\'offrir, ni le partager, ni l\'annuler', function () {
    $pass = buyFor($this->awa, $this->event, '0505050505');

    // Dans l'historique de l'acheteur (motif « Offert »), plus dans « À venir ».
    expect(myPassCodes($this->awa))->not->toContain($pass->code)
        ->and(myPassCodes($this->awa, 'history'))->toContain($pass->code);
    Sanctum::actingAs($this->awa, ['customer']);
    $this->getJson('/api/v1/me/passes?status=history')->assertJsonPath('data.0.history.reason', 'gifted')->assertJsonPath('data.0.history.reason_label', 'Offert');

    Sanctum::actingAs($this->awa, ['customer']);
    $this->getJson("/api/v1/passes/{$pass->code}")->assertOk()
        ->assertJsonPath('data.ownership', 'gifted')
        ->assertJsonPath('data.qr', null)
        ->assertJsonPath('data.qr_token', null)
        ->assertJsonPath('data.public_url', null)
        ->assertJsonPath('data.gift.offered_to.phone', '+2250505050505');

    $this->postJson("/api/v1/passes/{$pass->code}/transfer", ['phone' => '0101010101'])->assertForbidden()->assertJsonPath('code', 'PASS_NOT_OWNED');
    $this->postJson("/api/v1/passes/{$pass->code}/share", ['phone' => '0101010101'])->assertForbidden()->assertJsonPath('code', 'PASS_NOT_OWNED');
    $this->postJson("/api/v1/passes/{$pass->code}/cancel")->assertForbidden()->assertJsonPath('code', 'PASS_NOT_OWNED');

    // Le bénéficiaire en est le détenteur, avec le QR.
    Sanctum::actingAs($this->ibou, ['customer']);
    $this->getJson("/api/v1/passes/{$pass->code}")->assertJsonPath('data.ownership', 'owner')->assertJsonPath('data.gift.offered_by.phone', '+2250707080839')
        ->assertJsonPath('data.gift.via', 'purchase');
    expect($this->getJson("/api/v1/passes/{$pass->code}")->json('data.qr.token'))->not->toBeNull()
        ->and($this->getJson("/api/v1/passes/{$pass->code}")->json('data.gift.received_at'))->not->toBeNull();
});

it('transféré : celui qui donne le garde dans son historique sans QR ; l\'ancien QR et l\'ancien lien ne marchent plus', function () {
    $pass = buyFor($this->awa, $this->event);
    $oldQr = app(PassTokenService::class)->rotating($pass->fresh());
    $oldLink = PassNotifier::publicUrl($pass->fresh());

    Sanctum::actingAs($this->awa, ['customer']);
    $this->postJson("/api/v1/passes/{$pass->code}/transfer", ['phone' => '05 05 05 05 05'])->assertOk()
        ->assertJsonPath('data.ownership', 'gifted')
        ->assertJsonPath('data.qr', null)
        ->assertJsonPath('data.history.reason', 'transferred')
        ->assertJsonPath('data.history.transferred_to.phone', '+2250505050505')
        ->assertJsonPath('data.transferable', false);

    expect(myPassCodes($this->awa))->not->toContain($pass->code)
        ->and(myPassCodes($this->awa, 'history'))->toContain($pass->code)
        ->and(myPassCodes($this->ibou))->toContain($pass->code);

    // Plus aucun droit pour Awa.
    Sanctum::actingAs($this->awa, ['customer']);
    $this->postJson("/api/v1/passes/{$pass->code}/transfer", ['phone' => '0101010101'])->assertForbidden()->assertJsonPath('code', 'PASS_NOT_OWNED');
    $this->postJson("/api/v1/passes/{$pass->code}/share", ['phone' => '0101010101'])->assertForbidden()->assertJsonPath('code', 'PASS_NOT_OWNED');

    // Celui qui l'a reçu : « transféré par Awa », avec la date.
    Sanctum::actingAs($this->ibou, ['customer']);
    $this->getJson("/api/v1/passes/{$pass->code}")->assertJsonPath('data.gift.via', 'transfer')->assertJsonPath('data.gift.offered_by.phone', '+2250707080839');
    expect($this->getJson("/api/v1/passes/{$pass->code}")->json('data.gift.received_at'))->not->toBeNull();

    // Un Pass acheté pour soi n'est pas un cadeau.
    Sanctum::actingAs($this->awa, ['customer']);
    $own = buyFor($this->awa, $this->event);
    $this->getJson("/api/v1/passes/{$own->code}")->assertJsonPath('data.gift.via', null)->assertJsonPath('data.gift.received', false);

    // L'ancien lien public est mort ; l'ancien QR est refusé au bus, le nouveau accepté.
    $this->get($oldLink)->assertStatus(410);
    app(MissionPlanner::class)->plan($this->event);
    $mission = Mission::query()->where('direction', Direction::Outbound)->sole();
    $conveyor = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->event->company_id]);
    $mission->update(['conveyor_id' => $conveyor->id]);
    Sanctum::actingAs($conveyor, ['conveyor']);
    $scan = fn (string $input) => $this->postJson('/api/v1/scans', ['mission_id' => $mission->id, 'input' => $input, 'client_uuid' => (string) Str::uuid()]);

    $scan($oldQr)->assertJsonPath('data.result', 'rouge')->assertJsonPath('data.reason', 'qr_perime');
    $scan(app(PassTokenService::class)->rotating($pass->fresh()))->assertJsonPath('data.result', 'vert');
});

it('transféré deux fois : chacun de ceux qui l\'ont donné le voit encore, seul le dernier peut s\'en servir', function () {
    $pass = buyFor($this->awa, $this->event);

    Sanctum::actingAs($this->awa, ['customer']);
    $this->postJson("/api/v1/passes/{$pass->code}/transfer", ['phone' => '0505050505'])->assertOk();
    Sanctum::actingAs($this->ibou, ['customer']);
    $this->postJson("/api/v1/passes/{$pass->code}/transfer", ['phone' => '0101010101'])->assertOk()
        ->assertJsonPath('data.history.transferred_to.phone', '+2250101010101');

    foreach ([$this->awa, $this->ibou] as $giver) {
        Sanctum::actingAs($giver, ['customer']);
        $this->getJson("/api/v1/passes/{$pass->code}")->assertOk()->assertJsonPath('data.ownership', 'gifted')->assertJsonPath('data.qr', null);
    }

    Sanctum::actingAs($this->yao, ['customer']);
    $this->getJson("/api/v1/passes/{$pass->code}")->assertJsonPath('data.ownership', 'owner')->assertJsonPath('data.gift.offered_by.phone', '+2250505050505')
        ->assertJsonPath('data.gift.via', 'transfer');
});

it('partagé : même QR pour les deux, seul le détenteur peut offrir, partager, annuler ou arrêter le partage', function () {
    $pass = buyFor($this->awa, $this->event);

    Sanctum::actingAs($this->awa, ['customer']);
    $this->postJson("/api/v1/passes/{$pass->code}/share", ['phone' => '0707080839'])->assertStatus(422)->assertJsonPath('code', 'PASS_SAME_HOLDER');
    $shared = $this->postJson("/api/v1/passes/{$pass->code}/share", ['phone' => '0505050505'])->assertOk()
        ->assertJsonPath('data.sharing.shared_with.phone', '+2250505050505');

    Sanctum::actingAs($this->ibou, ['customer']);
    $view = $this->getJson("/api/v1/passes/{$pass->code}")->assertOk()
        ->assertJsonPath('data.ownership', 'shared_with_me')
        ->assertJsonPath('data.sharing.shared_by.phone', '+2250707080839')
        ->assertJsonPath('data.transferable', false);
    expect($view->json('data.qr.token'))->toBe($shared->json('data.qr.token'));

    $this->postJson("/api/v1/passes/{$pass->code}/transfer", ['phone' => '0101010101'])->assertForbidden()->assertJsonPath('code', 'PASS_NOT_OWNED');
    $this->postJson("/api/v1/passes/{$pass->code}/share", ['phone' => '0101010101'])->assertForbidden()->assertJsonPath('code', 'PASS_NOT_OWNED');
    $this->deleteJson("/api/v1/passes/{$pass->code}/share")->assertForbidden()->assertJsonPath('code', 'PASS_NOT_OWNED');

    // Arrêt du partage : le Pass disparaît de la liste d'Ibou.
    Sanctum::actingAs($this->awa, ['customer']);
    $this->deleteJson("/api/v1/passes/{$pass->code}/share")->assertOk()->assertJsonPath('data.sharing.shared', false);
    expect(myPassCodes($this->ibou))->not->toContain($pass->code);
    Sanctum::actingAs($this->ibou, ['customer']);
    $this->getJson("/api/v1/passes/{$pass->code}")->assertNotFound();
});

it('offrir un Pass partagé arrête le partage ; un Pass dont l\'aller est utilisé ne s\'offre plus', function () {
    $pass = buyFor($this->awa, $this->event);

    Sanctum::actingAs($this->awa, ['customer']);
    $this->postJson("/api/v1/passes/{$pass->code}/share", ['phone' => '0101010101'])->assertOk();
    $this->postJson("/api/v1/passes/{$pass->code}/transfer", ['phone' => '0505050505'])->assertOk();

    expect($pass->fresh()->shared_with_id)->toBeNull()->and(myPassCodes($this->yao))->not->toContain($pass->code);

    $used = buyFor($this->awa, $this->event);
    $used->forceFill(['status' => PassStatus::OutboundUsed])->save();
    Sanctum::actingAs($this->awa, ['customer']);
    $this->postJson("/api/v1/passes/{$used->code}/transfer", ['phone' => '0505050505'])->assertStatus(422)->assertJsonPath('code', 'PASS_NOT_TRANSFERABLE');
    $this->postJson("/api/v1/passes/{$used->code}/transfer", ['phone' => '0707080839'])->assertStatus(422);
    $this->postJson("/api/v1/passes/{$used->code}/transfer", ['phone' => 'pas-un-numero'])->assertStatus(422)->assertJsonValidationErrors('phone');
});

it('liste tous les Pass achetés, même transférés ou offerts depuis', function () {
    $kept = buyFor($this->awa, $this->event);
    $transferred = buyFor($this->awa, $this->event);
    $gift = buyFor($this->awa, $this->event, '0101010101');
    $received = buyFor($this->ibou, $this->event);

    Sanctum::actingAs($this->awa, ['customer']);
    $this->postJson("/api/v1/passes/{$transferred->code}/transfer", ['phone' => '0505050505'])->assertOk();
    Sanctum::actingAs($this->ibou, ['customer']);
    $this->postJson("/api/v1/passes/{$received->code}/transfer", ['phone' => '0707080839'])->assertOk();

    Sanctum::actingAs($this->awa, ['customer']);
    $purchased = collect($this->getJson('/api/v1/me/passes?status=purchased')->assertOk()->json('data'))->keyBy('code');

    expect($purchased->keys()->sort()->values()->all())->toBe(collect([$kept->code, $transferred->code, $gift->code])->sort()->values()->all())
        ->and($purchased[$kept->code]['ownership'])->toBe('owner')
        ->and($purchased[$transferred->code]['ownership'])->toBe('gifted')
        ->and($purchased[$transferred->code]['history']['reason'])->toBe('transferred')
        ->and($purchased[$gift->code]['ownership'])->toBe('gifted');

    // « all » : toute la liste, y compris le Pass reçu d'Ibou (pas acheté par Awa).
    $all = collect($this->getJson('/api/v1/me/passes?status=all')->json('data'))->pluck('code');
    expect($all)->toContain($kept->code, $transferred->code, $gift->code, $received->code)->toHaveCount(4);
});

it('affiche sur le site l\'onglet « Mes achats » avec les Pass transférés', function () {
    $transferred = buyFor($this->awa, $this->event);
    Sanctum::actingAs($this->awa, ['customer']);
    $this->postJson("/api/v1/passes/{$transferred->code}/transfer", ['phone' => '0505050505'])->assertOk();

    $this->actingAs($this->awa, 'customer');
    Livewire\Livewire::test(PassesIndex::class)
        ->assertDontSee($transferred->code)
        ->set('period', 'achats')
        ->assertSee([$transferred->code, 'Mes achats']);
});

it('historique : 2 Pass achetés dont 1 transféré, les 2 y sont, chacun avec son statut', function () {
    $kept = buyFor($this->awa, $this->event);
    $transferred = buyFor($this->awa, $this->event);
    $received = buyFor($this->ibou, $this->event);

    Sanctum::actingAs($this->awa, ['customer']);
    $this->postJson("/api/v1/passes/{$transferred->code}/transfer", ['phone' => '0505050505'])->assertOk();

    $history = collect($this->getJson('/api/v1/me/passes?status=history')->assertOk()->json('data'))->keyBy('code');

    expect($history->keys()->sort()->values()->all())->toBe(collect([$kept->code, $transferred->code])->sort()->values()->all())
        ->and($history[$kept->code]['ownership'])->toBe('owner')
        ->and($history[$kept->code]['history']['reason'])->toBeNull()
        ->and($history[$kept->code]['status_label'])->toBe('Valide')
        ->and($history[$kept->code]['qr'])->not->toBeNull()
        ->and($history[$transferred->code]['ownership'])->toBe('gifted')
        ->and($history[$transferred->code]['history']['reason_label'])->toBe('Transféré')
        ->and($history[$transferred->code]['qr'])->toBeNull();

    // « À venir » : seulement le Pass gardé.
    expect(myPassCodes($this->awa))->toBe([$kept->code]);

    // Ibou : le Pass reçu est à venir ; son propre achat est aussi dans son historique.
    expect(myPassCodes($this->ibou))->toContain($transferred->code, $received->code)
        ->and(myPassCodes($this->ibou, 'history'))->toBe([$received->code]);
});

it('regroupe les Pass par événement puis par offre et type, quelle que soit la commande', function () {
    $this->event->update(['name' => 'Concert A']);
    $this->event->offers()->create(['offer' => Offer::Premium, 'bus_count' => 1, 'seats_per_bus' => 10]);
    $this->event->prices()->create(['zone' => 1, 'offer' => Offer::Premium, 'pass_type' => PassType::RoundTrip, 'price' => 5000]);
    $other = eventOnSale(10, ['name' => 'Concert B', 'starts_at' => '2026-11-20 18:00', 'ends_at' => '2026-11-20 23:00']);

    // Trois commandes séparées pour le Concert A, une pour le Concert B.
    $a1 = buyFor($this->awa, $this->event);
    $a2 = buyFor($this->awa, $this->event);
    $order = app(CreateOrder::class)->handle($this->awa, $this->event, $this->event->boardingPoints->first()->id, Offer::Premium, PassType::RoundTrip, 1, SalesChannel::App);
    $payment = app(InitiatePayment::class)->handle($order, PaymentMethod::Wave, $this->awa->phone)['payment'];
    app(ApplyPaymentResult::class)->handle($payment, PaymentStatus::Succeeded);
    $premium = $order->passes()->sole();
    $b1 = buyFor($this->awa, $other);

    Sanctum::actingAs($this->awa, ['customer']);
    $data = $this->getJson('/api/v1/me/passes?group=event')->assertOk()->json('data');

    expect(array_column(array_column($data, 'event'), 'name'))->toBe(['Concert A', 'Concert B'])
        ->and($data[0]['passes_count'])->toBe(3)
        ->and(array_column($data[0]['groups'], 'label'))->toBe(['Standard · Aller-retour', 'Premium · Aller-retour'])
        ->and(array_column($data[0]['groups'][0]['passes'], 'code'))->toBe([$a1->code, $a2->code])
        ->and($data[0]['groups'][1]['passes'][0]['code'])->toBe($premium->code)
        ->and($data[0]['groups'][1]['passes'][0]['qr'])->not->toBeNull()
        ->and($data[1]['groups'][0]['passes'][0]['code'])->toBe($b1->code);

    // Historique regroupé : le plus récent d'abord ; sans « group », la réponse reste une liste plate.
    $history = $this->getJson('/api/v1/me/passes?status=history&group=event')->assertOk()->json('data');
    expect(array_column(array_column($history, 'event'), 'name'))->toBe(['Concert B', 'Concert A']);
    $this->getJson('/api/v1/me/passes')->assertJsonPath('data.0.code', $a1->code);
    $this->getJson('/api/v1/me/passes?group=autre')->assertUnprocessable();

    // Site : un bloc par événement, un sous-bloc par offre et type.
    $this->actingAs($this->awa, 'customer');
    Livewire\Livewire::test(PassesIndex::class)
        ->assertSeeInOrder(['Concert A', '3 Pass', 'Standard · Aller-retour', $a1->code, $a2->code, 'Premium · Aller-retour', $premium->code, 'Concert B', $b1->code]);
});

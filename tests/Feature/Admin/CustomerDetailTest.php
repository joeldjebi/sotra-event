<?php

use App\Actions\Orders\CreateOrder;
use App\Actions\Passes\TransferPass;
use App\Actions\Payments\ApplyPaymentResult;
use App\Actions\Payments\InitiatePayment;
use App\Enums\Offer;
use App\Enums\PassType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Enums\Role;
use App\Enums\SalesChannel;
use App\Enums\StaffRole;
use App\Livewire\Admin\CallCenter;
use App\Livewire\Admin\CustomerDetail;
use App\Livewire\Admin\MobileUsersTable;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Staff;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

beforeEach(function () {
    $this->event = eventOnSale(10, ['name' => 'Concert Ebimpé']);
    $this->customer = Customer::factory()->create(['phone' => '+2250707080839', 'first_name' => 'Awa', 'last_name' => 'Koné']);
    $this->friend = Customer::factory()->create(['phone' => '+2250505050505', 'first_name' => 'Ibou', 'last_name' => 'Traoré']);

    $order = app(CreateOrder::class)->handle($this->customer, $this->event, $this->event->boardingPoints->first()->id, Offer::Standard, PassType::RoundTrip, 2, SalesChannel::App);
    $failed = app(InitiatePayment::class)->handle($order, PaymentMethod::Wave, $this->customer->phone)['payment'];
    app(ApplyPaymentResult::class)->handle($failed, PaymentStatus::Failed, 'Solde insuffisant');
    $payment = app(InitiatePayment::class)->handle($order->fresh(), PaymentMethod::Wave, $this->customer->phone)['payment'];
    app(ApplyPaymentResult::class)->handle($payment, PaymentStatus::Succeeded);

    $this->order = $order->fresh('passes');
    app(TransferPass::class)->handle($this->order->passes->first(), $this->customer, '0505050505');

    $this->actingAs(userWithRole(Role::SuperAdmin));
});

it('ouvre la fiche complète d\'un spectateur depuis la liste et trace la consultation', function () {
    $this->get('/admin/utilisateurs-mobiles')->assertSee(route('admin.mobile-users.customer', $this->customer->id), false);

    $this->get(route('admin.mobile-users.customer', $this->customer->id))
        ->assertOk()
        ->assertSee(['Awa Koné', '+2250707080839', 'Pass achetés', 'Concert Ebimpé', $this->order->reference]);

    expect(AuditLog::query()->where('action', 'customer_viewed')->count())->toBe(1);
});

it('montre commandes, paiements réussis et échoués, Pass, transferts et messages', function () {
    $transferred = $this->order->passes->first()->fresh();

    Livewire::test(CustomerDetail::class, ['customerId' => $this->customer->id])
        ->set('tab', 'commandes')
        ->assertSee([$this->order->reference, '2 × Standard aller-retour', 'Solde insuffisant'])
        ->set('tab', 'pass')
        ->assertSee($this->order->passes->last()->fresh()->code)
        // Comme dans l'app : le Pass transféré reste visible, dans l'historique et sans QR.
        ->assertSee([$transferred->code, 'Donné à Ibou Traoré'])
        ->set('tab', 'transferts')
        ->assertSee(['Donné', 'Ibou Traoré · +2250505050505', $transferred->code])
        ->set('tab', 'messages')
        ->assertSee('SMS reçus');

    // Côté bénéficiaire : le Pass reçu, avec son origine.
    Livewire::test(CustomerDetail::class, ['customerId' => $this->friend->id])
        ->set('tab', 'pass')
        ->assertSee([$transferred->code, 'Offert ou transféré par Awa Koné'])
        ->set('tab', 'transferts')
        ->assertSee('Reçu');
});

it('réserve la fiche aux profils qui voient les utilisateurs mobiles', function () {
    $this->actingAs(userWithRole(Role::CallCenter))
        ->get(route('admin.mobile-users.customer', $this->customer->id))
        ->assertForbidden();
});

it('ouvre le centre d\'appel directement sur le spectateur de la fiche', function () {
    Livewire::withQueryParams(['q' => $this->customer->phone])
        ->test(CallCenter::class)
        ->assertSet('customerId', $this->customer->id)
        ->assertSee('Awa');
});

it('modifie le profil d\'un spectateur, en refusant un numéro déjà pris', function () {
    Livewire::test(CustomerDetail::class, ['customerId' => $this->customer->id])
        ->call('edit')
        ->set('firstName', 'Awa Marie')
        ->set('phone', '05 05 05 05 05')
        ->call('saveProfile')
        ->assertHasErrors('phone')
        ->set('phone', '07 07 07 07 07')
        ->set('email', 'awa@example.ci')
        ->call('saveProfile')
        ->assertHasNoErrors();

    expect($this->customer->fresh()->only(['first_name', 'phone', 'email']))->toBe(['first_name' => 'Awa Marie', 'phone' => '+2250707070707', 'email' => 'awa@example.ci'])
        ->and(AuditLog::query()->where('action', 'customer_updated')->exists())->toBeTrue();
});

it('suspend un spectateur : sessions coupées, connexion refusée dans l\'app, puis réactivation', function () {
    $this->customer->forceFill(['password' => 'Abidjan2026'])->save();
    $token = $this->customer->createToken('iPhone', ['customer'])->plainTextToken;

    Livewire::test(CustomerDetail::class, ['customerId' => $this->customer->id])
        ->call('confirmDisable')
        ->call('disable')
        ->assertHasErrors('disableReason')
        ->set('disableReason', 'Fraude au paiement')
        ->call('disable')
        ->assertSee('Compte suspendu le');

    expect($this->customer->fresh()->isDisabled())->toBeTrue()->and($this->customer->tokens()->count())->toBe(0);

    app('auth')->forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/me/passes')->assertUnauthorized();
    $this->postJson('/api/v1/auth/login', ['phone' => '0707080839', 'audience' => 'customer', 'password' => 'Abidjan2026', 'device_name' => 'iPhone'])
        ->assertForbidden()->assertJsonPath('code', 'ACCOUNT_DISABLED');

    $this->actingAs(userWithRole(Role::SuperAdmin));
    Livewire::test(CustomerDetail::class, ['customerId' => $this->customer->id])->call('enable');

    $this->postJson('/api/v1/auth/login', ['phone' => '0707080839', 'audience' => 'customer', 'password' => 'Abidjan2026', 'device_name' => 'iPhone'])->assertOk();
});

it('coupe aussi la session du site d\'un spectateur suspendu', function () {
    $this->customer->forceFill(['disabled_at' => now(), 'disabled_reason' => 'Abus'])->save();

    $this->actingAs($this->customer, 'customer')->get('/mes-pass')->assertRedirect(route('site.login'));
    expect(auth('customer')->check())->toBeFalse();
});

it('supprime un compte seulement sans Pass à venir et avec la confirmation', function () {
    Livewire::test(CustomerDetail::class, ['customerId' => $this->customer->id])
        ->call('confirmDelete')
        ->set('deleteConfirmation', 'SUPPRIMER')
        ->call('deleteAccount')
        ->assertHasErrors('deleteConfirmation');

    expect($this->customer->fresh()->anonymized_at)->toBeNull();

    $this->travelTo($this->event->ends_at->copy()->addDay());

    Livewire::test(CustomerDetail::class, ['customerId' => $this->customer->id])
        ->set('deleteConfirmation', 'oui')
        ->call('deleteAccount')
        ->assertHasErrors('deleteConfirmation')
        ->set('deleteConfirmation', 'SUPPRIMER')
        ->call('deleteAccount')
        ->assertRedirect(route('admin.mobile-users'));

    expect($this->customer->fresh()->anonymized_at)->not->toBeNull()
        ->and($this->customer->fresh()->phone)->toBe('supprime-'.$this->customer->id);
});

it('réserve les actions au droit de gestion : la direction commerciale de la plateforme ne peut que consulter', function () {
    $viewer = userWithRole(Role::PlatformCommercial);
    $viewer->givePermissionTo(Permission::MobileUsersView->value);
    $this->actingAs($viewer);

    Livewire::test(CustomerDetail::class, ['customerId' => $this->customer->id])
        ->assertDontSee('wire:click="confirmDisable"', false)
        ->call('confirmDisable')
        ->assertForbidden();
});

it('désactive un convoyeur depuis la liste du personnel et le déconnecte', function () {
    $conveyor = Staff::factory()->role(StaffRole::Conveyor)->create();
    $conveyor->createToken('PDA', ['conveyor']);

    Livewire::test(MobileUsersTable::class)
        ->set('tab', 'personnel')
        ->call('toggleStaff', $conveyor->id);

    expect($conveyor->fresh()->is_active)->toBeFalse()->and($conveyor->tokens()->count())->toBe(0);
});

it('affiche la réponse de l\'API que l\'app du spectateur reçoit pour chaque Pass et commande, secrets masqués', function () {
    $transferred = $this->order->passes->first()->fresh();
    $kept = $this->order->passes->last()->fresh();

    // Pass transféré, vu par celle qui l'a donné : comme dans l'app, sans QR, dans l'historique.
    $component = Livewire::test(CustomerDetail::class, ['customerId' => $this->customer->id])
        ->set('tab', 'pass')
        ->assertSee(['Historique', 'Offert ou transféré (sans QR)'])
        ->call('showApiResponse', 'pass', $transferred->id)
        ->assertSet('showApi', true)
        ->assertSet('apiTitle', 'GET /api/v1/passes/'.$transferred->code);

    $data = json_decode($component->get('apiJson'), true)['data'];
    expect($data['ownership'])->toBe('gifted')
        ->and($data['qr'])->toBeNull()
        ->and($data['history']['reason'])->toBe('transferred')
        ->and($data['history']['transferred_to']['phone'])->toBe('+2250505050505');

    // Pass gardé : QR présent mais secrets masqués.
    $data = json_decode($component->call('showApiResponse', 'pass', $kept->id)->get('apiJson'), true)['data'];
    expect($data['ownership'])->toBe('owner')
        ->and($data['qr']['totp_secret_hex'])->toEndWith('… (masqué)')
        ->and($data['qr_token'])->toEndWith('… (masqué)')
        ->and($component->get('apiJson'))->not->toContain($kept->qr_secret);

    // Même Pass vu par celui qui l'a reçu.
    $data = json_decode(Livewire::test(CustomerDetail::class, ['customerId' => $this->friend->id])->call('showApiResponse', 'pass', $transferred->id)->get('apiJson'), true)['data'];
    expect($data['ownership'])->toBe('owner')->and($data['gift']['offered_by']['phone'])->toBe('+2250707080839');

    // Commande.
    $data = json_decode($component->call('showApiResponse', 'order', $this->order->id)->get('apiJson'), true)['data'];
    expect($data['reference'])->toBe($this->order->reference)->and($data['items'])->toHaveCount(1);

    // Un Pass qu'il ne voit pas dans l'app n'est pas affiché.
    $other = paidOrder($this->event, 1)->passes->first();
    Livewire::test(CustomerDetail::class, ['customerId' => $this->friend->id])->call('showApiResponse', 'pass', $other->id)->assertNotFound();
});

it('montre dans l\'onglet « Réponse de l\'app » la même réponse que GET /me/passes pour ce spectateur', function () {
    $transferred = $this->order->passes->first()->fresh();

    // Par défaut : regroupé par événement (format de l'accordéon de l'app).
    Livewire::test(CustomerDetail::class, ['customerId' => $this->customer->id])
        ->set('tab', 'api')
        ->assertSet('appListGrouped', true)
        ->assertSee('GET /api/v1/me/passes?status=history&amp;group=event', false);

    // Case décochée : liste plate.
    $component = Livewire::test(CustomerDetail::class, ['customerId' => $this->customer->id])
        ->set('tab', 'api')
        ->set('appListGrouped', false)
        ->assertSee('GET /api/v1/me/passes?status=history');

    // Comparaison avec l'API réelle appelée par le spectateur (hors secrets masqués).
    $strip = fn (array $pass) => collect($pass)->except(['qr_token', 'qr', 'public_url', 'wallet'])->all();
    $console = collect(json_decode($component->viewData('appListJson'), true)['data'])->map($strip)->all();
    Sanctum::actingAs($this->customer, ['customer']);
    $api = collect($this->getJson('/api/v1/me/passes?status=history')->json('data'))->map($strip)->all();

    expect($console)->toBe($api)
        ->and(collect($console)->pluck('code'))->toContain($transferred->code);

    // Autres vues, et secrets masqués.
    $this->actingAs(userWithRole(Role::SuperAdmin));
    $upcoming = Livewire::test(CustomerDetail::class, ['customerId' => $this->customer->id])->set('tab', 'api')->set('appListGrouped', false)->set('appListStatus', 'upcoming');
    $json = $upcoming->viewData('appListJson');
    expect($json)->toContain('… (masqué)')->not->toContain((string) $this->order->passes->last()->fresh()->qr_secret);
});

it('montre aussi la réponse regroupée par événement, identique à l\'API', function () {
    $component = Livewire::test(CustomerDetail::class, ['customerId' => $this->customer->id])
        ->set('tab', 'api')
        ->set('appListStatus', 'history')
        ->set('appListGrouped', true)
        ->assertSee('group=event');

    $strip = fn (array $events) => array_map(fn (array $event) => [...$event, 'groups' => array_map(fn (array $group) => [...$group, 'passes' => array_map(
        fn (array $pass) => collect($pass)->except(['qr_token', 'qr', 'public_url', 'wallet'])->all(), $group['passes'])], $event['groups'])], $events);
    $console = $strip(json_decode($component->viewData('appListJson'), true)['data']);

    Sanctum::actingAs($this->customer, ['customer']);
    $api = $strip($this->getJson('/api/v1/me/passes?status=history&group=event')->json('data'));

    expect($console)->toBe($api)
        ->and($console[0]['event']['name'])->toBe('Concert Ebimpé')
        ->and($console[0]['passes_count'])->toBe(2)
        ->and($console[0]['groups'][0]['label'])->toBe('Standard · Aller-retour');
});

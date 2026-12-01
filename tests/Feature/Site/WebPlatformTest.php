<?php

use App\Enums\ComplaintCategory;
use App\Enums\ComplaintStatus;
use App\Livewire\Site\Complaints;
use App\Livewire\Site\Home;
use App\Models\Complaint;
use App\Models\Customer;
use App\Models\EventCategory;
use Livewire\Livewire;

beforeEach(function () {
    $this->concert = eventOnSale(attributes: ['name' => 'Gala de Yopougon']);
    $this->concert->update(['event_category_id' => EventCategory::query()->where('slug', 'concert')->value('id'), 'starts_at' => now()->addDays(3)->setTime(20, 0), 'ends_at' => now()->addDays(3)->setTime(23, 0)]);
    $this->match = eventOnSale(attributes: ['name' => 'Derby d\'Abidjan']);
    $this->match->update(['event_category_id' => EventCategory::query()->where('slug', 'football')->value('id'), 'starts_at' => now()->addDays(20)->setTime(18, 0), 'ends_at' => now()->addDays(20)->setTime(21, 0)]);
});

it('filtre les événements par catégorie, période, commune, offre et prix', function () {
    Livewire::test(Home::class)
        ->assertSee('Gala de Yopougon')->assertSee('Derby d')
        ->assertSee('Concert')->assertSee('Football')
        ->set('category', 'football')
        ->assertDontSee('Gala de Yopougon')->assertSee('Derby d')
        ->set('category', '')
        ->set('dateFrom', now()->toDateString())->set('dateTo', now()->addDays(7)->toDateString())
        ->assertSee('Gala de Yopougon')->assertDontSee('Derby d')
        ->call('resetFilters')
        ->set('commune', 'ABO')
        ->assertSee('Aucun événement ne correspond')
        ->set('commune', 'YOP')
        ->assertSee('Gala de Yopougon')
        ->set('maxPrice', '1000')
        ->assertSee('Aucun événement ne correspond')
        ->call('resetFilters')
        ->set('offer', 'gold')
        ->assertSee('Aucun événement ne correspond');
});

it('propose des raccourcis de période', function () {
    $this->travelTo(now()->startOfWeek()->addDays(2));

    Livewire::test(Home::class)
        ->call('period', 'semaine')
        ->assertSet('dateFrom', now()->toDateString())
        ->assertSet('dateTo', now()->endOfWeek()->toDateString())
        ->call('period', 'mois')
        ->assertSet('dateTo', now()->endOfMonth()->toDateString());
});

it('affiche la fiche événement avec ses informations et la carte des départs', function () {
    $this->get(route('site.events.show', $this->concert->slug))
        ->assertOk()
        ->assertSee('Gala de Yopougon')
        ->assertSee('Points d\'embarquement', false)
        ->assertSee('data-map', false)
        ->assertSee('Choisir mon Pass');
});

it('montre ses réclamations et la réponse de la compagnie au spectateur', function () {
    $customer = Customer::factory()->create(['phone' => '+2250707080839']);
    $other = Customer::factory()->create();
    $base = ['event_id' => $this->concert->id, 'company_id' => $this->concert->company_id, 'category' => ComplaintCategory::MissedBus, 'title' => 'Bus parti', 'details' => 'Le bus est parti en avance.'];
    Complaint::query()->withoutGlobalScopes()->create($base + ['number' => 'REC-1', 'customer_id' => $customer->id, 'status' => ComplaintStatus::Resolved, 'resolution' => 'Nous vous remboursons le trajet aller.', 'resolved_at' => now()]);
    Complaint::query()->withoutGlobalScopes()->create($base + ['number' => 'REC-2', 'customer_id' => $other->id, 'status' => ComplaintStatus::Open, 'details' => 'Réclamation d\'un autre client']);

    $this->actingAs($customer, 'customer');

    Livewire::test(Complaints::class)
        ->assertSee('REC-1')
        ->assertSee('Nous vous remboursons le trajet aller.')
        ->assertDontSee('REC-2');

    $this->get(route('site.complaints'))->assertOk();
    $this->get(route('site.account'))->assertSee(route('site.complaints'));
});

it('rend la plateforme installable et utilisable hors ligne', function () {
    $this->get('/')->assertSee('/manifest.webmanifest', false)->assertSee('/sw.js', false)->assertSee('site-theme', false);
    $this->get(route('site.offline'))->assertOk()->assertSee('Vous êtes hors ligne');

    $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true);

    expect($manifest['display'])->toBe('standalone')
        ->and(file_exists(public_path('sw.js')))->toBeTrue()
        ->and(collect($manifest['icons'])->every(fn (array $icon) => file_exists(public_path(ltrim($icon['src'], '/')))))->toBeTrue();
});

it('garde les Pass à venir pour l\'usage hors ligne', function () {
    $pass = paidOrder($this->concert, 1)->passes->first();
    $this->actingAs($pass->holder, 'customer');

    $this->get(route('site.passes.index'))->assertOk()->assertSee('data-offline-keep', false);
});

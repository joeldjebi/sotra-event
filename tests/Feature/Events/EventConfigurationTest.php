<?php

use App\Enums\EventStatus;
use App\Enums\Offer;
use App\Enums\PassType;
use App\Enums\Role;
use App\Livewire\Admin\Events\BoardingPointsStep;
use App\Livewire\Admin\Events\InformationStep;
use App\Livewire\Admin\Events\OfferCapacity;
use App\Livewire\Admin\Events\PricingStep;
use App\Livewire\Admin\Events\PublicationStep;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Event;
use App\Models\EventCategory;
use App\Models\Order;
use App\Models\Promoter;
use App\Models\Venue;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(userWithRole(Role::Operator));
    $this->venue = Venue::factory()->create(['location' => Point::makeGeodetic(5.4925, -4.0791)]);
});

/**
 * Événement en brouillon au stade (fin prévue 23 h) avec ses relations chargées.
 */
function draftEvent(array $attributes = []): Event
{
    return Event::factory()->create(['venue_id' => test()->venue->id] + $attributes);
}

it('crée un brouillon et reprend la commission par défaut de la compagnie (AD-01)', function () {
    $company = Company::factory()->create(['default_commission_rate' => 12]);
    $promoter = Promoter::factory()->create();
    $lead = userWithRole(Role::TransportLead, ['promoter_id' => $promoter->id]);

    $component = Livewire::test(InformationStep::class)
        ->set('name', 'Concert au stade d\'Ebimpé')
        ->set('event_category_id', EventCategory::query()->where('slug', 'concert')->value('id'))
        ->set('venue_id', $this->venue->id)
        ->set('date', '2026-11-15')
        ->set('start_time', '18:00')
        ->set('end_time', '00:30')
        ->set('promoter_id', $promoter->id)
        ->set('transport_lead_id', $lead->id)
        ->set('company_id', $company->id)
        ->assertSet('commission_rate', '12')
        ->call('save')
        ->assertHasNoErrors();

    $event = Event::query()->sole();

    expect($event->status)->toBe(EventStatus::Draft)
        ->and($event->slug)->toBe('concert-au-stade-debimpe-2026-11-15')
        ->and($event->ends_at->toDateTimeString())->toBe('2026-11-16 00:30:00')
        ->and((float) $event->fee_rate)->toBe(2.0);

    $component->assertRedirect(route('admin.events.edit', ['event' => $event, 'etape' => 2]));
});

it('choisit d\'office la seule compagnie active, et laisse choisir quand il y en a plusieurs', function () {
    Company::query()->update(['is_active' => false]);
    $only = Company::factory()->create(['default_commission_rate' => 9]);

    Livewire::test(InformationStep::class)
        ->assertSet('company_id', $only->id)
        ->assertSet('commission_rate', '9')
        ->assertSee('Seule compagnie active : choisie d\'office.');

    Company::factory()->create();

    Livewire::test(InformationStep::class)
        ->assertSet('company_id', null)
        ->assertSee('Plusieurs compagnies actives');
});

it('reprend d\'office le chef de projet transport du promoteur choisi', function () {
    $promoter = Promoter::factory()->create();
    $admin = userWithRole(Role::PromoterAdmin, ['promoter_id' => $promoter->id, 'name' => 'Admin Promoteur']);
    $lead = userWithRole(Role::TransportLead, ['promoter_id' => $promoter->id, 'name' => 'Awa Chef Transport']);
    $foreignLead = userWithRole(Role::TransportLead);
    $withoutLead = Promoter::factory()->create();

    Livewire::test(InformationStep::class)
        ->set('promoter_id', $promoter->id)
        ->assertSet('transport_lead_id', $lead->id)
        ->assertSee('Awa Chef Transport')
        ->assertDontSee('name="transport_lead_id"', false)
        ->set('transport_lead_id', $foreignLead->id)
        ->set('name', 'Gala')->set('event_category_id', EventCategory::query()->where('slug', 'concert')->value('id'))
        ->set('venue_id', $this->venue->id)->set('date', '2026-11-15')->set('start_time', '18:00')->set('end_time', '23:00')
        ->set('company_id', Company::factory()->create()->id)
        ->call('save')
        ->assertHasNoErrors();

    expect(Event::query()->sole()->transport_lead_id)->toBe($lead->id);

    Livewire::test(InformationStep::class)
        ->set('promoter_id', $withoutLead->id)
        ->assertSet('transport_lead_id', null)
        ->assertSee('Ce promoteur n\'a pas encore de chef de projet transport', false);
});

it('décale les horaires des points quand la date de l\'événement change', function () {
    $event = draftEvent(['starts_at' => '2026-11-15 18:00', 'ends_at' => '2026-11-15 23:00']);
    Livewire::test(BoardingPointsStep::class, ['event' => $event])
        ->set('commune_code', 'YOP')->set('place', 'Gare Siporex')->set('latitude', '5.3446')->set('longitude', '-4.0802')
        ->set('departure_time', '15:30')->set('return_time', '23:30')
        ->call('save');

    Livewire::test(InformationStep::class, ['event' => $event->fresh()])
        ->set('date', '2026-11-22')
        ->call('save')
        ->assertHasNoErrors();

    expect($event->boardingPoints()->sole()->departure_at->toDateTimeString())->toBe('2026-11-22 15:30:00');
});

it('ajoute un point d\'embarquement avec distance et zone calculées (AD-02, RG-06)', function () {
    $event = draftEvent(['starts_at' => '2026-11-15 18:00', 'ends_at' => '2026-11-15 23:00']);

    Livewire::test(BoardingPointsStep::class, ['event' => $event])
        ->call('create')
        ->set('commune_code', 'ABO')
        ->set('place', 'Gare d\'Abobo')
        ->set('latitude', '5.4180')
        ->set('longitude', '-4.0200')
        ->set('departure_time', '15:45')
        ->set('return_time', '00:30')
        ->call('save')
        ->assertHasNoErrors();

    $point = $event->boardingPoints()->sole();

    expect($point->commune)->toBe('Abobo')
        ->and((float) $point->distance_km)->toEqualWithDelta(10.5, 0.3)
        ->and($point->zone)->toBe(1)
        ->and($point->return_departure_at->toDateTimeString())->toBe('2026-11-16 00:30:00')
        ->and($point->travel_minutes)->toBeGreaterThan(0)
        ->and($point->boardingCallAt()->format('H:i'))->toBe('15:30');
});

it('refuse un retour avant la fin prévue et un aller après le début (AD-06)', function () {
    $event = draftEvent(['starts_at' => '2026-11-15 18:00', 'ends_at' => '2026-11-15 23:00']);

    Livewire::test(BoardingPointsStep::class, ['event' => $event])
        ->set('commune_code', 'YOP')->set('place', 'Siporex')->set('latitude', '5.3446')->set('longitude', '-4.0802')
        ->set('departure_time', '18:30')
        ->set('return_time', '22:00')
        ->call('save')
        ->assertHasErrors(['departure_time', 'return_time']);
});

it('exige une justification pour forcer la zone', function () {
    $event = draftEvent(['starts_at' => '2026-11-15 18:00', 'ends_at' => '2026-11-15 23:00']);

    Livewire::test(BoardingPointsStep::class, ['event' => $event])
        ->set('commune_code', 'YOP')->set('place', 'Siporex')->set('latitude', '5.3446')->set('longitude', '-4.0802')
        ->set('zone_forced', true)->set('forced_zone', '1')
        ->call('save')
        ->assertHasErrors('zone_justification')
        ->set('zone_justification', 'Accès direct par l\'autoroute')
        ->call('save')
        ->assertHasNoErrors();

    expect($event->boardingPoints()->sole())->zone->toBe(1)->zone_forced->toBeTrue();
});

it('préremplit la grille avec l\'exemple du CDC et l\'enregistre (AD-03)', function () {
    $event = draftEvent();

    Livewire::test(PricingStep::class, ['event' => $event])
        ->assertSet('prices.aller_retour.1.standard', '3000')
        ->assertSet('prices.aller_simple.1.standard', '2000')
        ->set('activeOffers', ['standard', 'premium'])
        ->call('save')
        ->assertHasNoErrors();

    expect($event->offers()->count())->toBe(2)
        ->and($event->prices()->where('pass_type', PassType::RoundTrip)->where('zone', 2)->where('offer', Offer::Premium)->value('price'))->toBe(5500)
        ->and($event->prices()->where('offer', Offer::Gold)->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'pricing_updated')->exists())->toBeTrue();
});

it('accepte un prix à partir de 1 FCFA et refuse 0', function () {
    $event = draftEvent(['starts_at' => '2026-11-15 18:00', 'ends_at' => '2026-11-15 23:00']);
    $event->boardingPoints()->create([
        'commune' => 'Abobo', 'commune_code' => 'ABO', 'place' => 'Gare', 'location' => Point::makeGeodetic(5.418, -4.02),
        'distance_km' => 10, 'zone' => 1, 'departure_at' => '2026-11-15 15:00', 'return_departure_at' => '2026-11-15 23:30',
    ]);

    Livewire::test(PricingStep::class, ['event' => $event])
        ->set('activeOffers', ['standard'])
        ->set('prices.aller_retour.1.standard', '0')
        ->set('prices.aller_simple.1.standard', '')
        ->set('prices.retour_simple.1.standard', '')
        ->call('save')
        ->assertHasErrors('prices.aller_retour.1.standard')
        ->set('prices.aller_retour.1.standard', '1')
        ->set('prices.aller_simple.1.standard', '1')
        ->call('save')
        ->assertHasNoErrors();

    expect($event->prices()->where('pass_type', 'aller_retour')->value('price'))->toBe(1);
});

it('exige l\'aller-retour des zones utilisées et applique RG-07 aux prix simples', function () {
    $event = draftEvent(['starts_at' => '2026-11-15 18:00', 'ends_at' => '2026-11-15 23:00']);
    $event->boardingPoints()->create([
        'commune' => 'Abobo', 'commune_code' => 'ABO', 'place' => 'Gare', 'location' => Point::makeGeodetic(5.418, -4.02),
        'distance_km' => 10, 'zone' => 1, 'departure_at' => '2026-11-15 15:00', 'return_departure_at' => '2026-11-15 23:30',
    ]);

    Livewire::test(PricingStep::class, ['event' => $event])
        ->set('activeOffers', ['standard'])
        ->set('prices.aller_retour.1.standard', '')
        ->call('save')
        ->assertHasErrors('prices.aller_retour.1.standard')
        ->set('prices.aller_retour.1.standard', '3000')
        ->set('prices.aller_simple.1.standard', '1500')
        ->call('save')
        ->assertHasErrors('prices.aller_simple.1.standard')
        ->set('prices.aller_simple.1.standard', '2000')
        ->call('save')
        ->assertHasNoErrors();
});

it('explique chaque montant incohérent de la grille, avec la case et la fourchette attendue', function () {
    $event = draftEvent(['starts_at' => '2026-11-15 18:00', 'ends_at' => '2026-11-15 23:00']);
    $event->boardingPoints()->create([
        'commune' => 'Abobo', 'commune_code' => 'ABO', 'place' => 'Gare', 'location' => Point::makeGeodetic(5.418, -4.02),
        'distance_km' => 10, 'zone' => 1, 'departure_at' => '2026-11-15 15:00', 'return_departure_at' => '2026-11-15 23:30',
    ]);

    $component = Livewire::test(PricingStep::class, ['event' => $event])
        ->set('activeOffers', ['standard', 'premium'])
        ->set('prices.aller_retour.1.standard', '3000')
        ->set('prices.aller_simple.1.standard', '1500')
        ->set('prices.retour_simple.1.standard', '3500')
        ->set('prices.aller_retour.1.premium', '')
        ->set('prices.aller_simple.2.premium', 'abc')
        ->set('prices.aller_simple.3.gold', 'ignoré car Gold est désactivé')
        ->call('save')
        ->assertHasErrors([
            'prices.aller_simple.1.standard', 'prices.retour_simple.1.standard', 'prices.aller_retour.1.premium', 'prices.aller_simple.2.premium',
        ])
        ->assertHasNoErrors('prices.aller_simple.3.gold')
        ->assertDispatched('notify')
        ->assertSee('Grille non enregistrée');

    $errors = $component->errors();

    expect($errors->first('prices.aller_simple.1.standard'))->toBe('Aller simple · Zone 1 · Standard : 1 500 FCFA est trop bas. Il doit dépasser la moitié de l\'aller-retour (3 000 FCFA ÷ 2 = 1 500 FCFA) (RG-07).')
        ->and($errors->first('prices.retour_simple.1.standard'))->toBe('Retour simple · Zone 1 · Standard : 3 500 FCFA dépasse l\'aller-retour (3 000 FCFA). Un trajet simple ne peut pas coûter plus cher (RG-07).')
        ->and($errors->first('prices.aller_retour.1.premium'))->toBe('Aller-retour · Zone 1 · Premium : obligatoire, car un point d\'embarquement est en zone 1.')
        ->and($errors->first('prices.aller_simple.2.premium'))->toBe('Aller simple · Zone 2 · Premium : saisissez un montant entier en FCFA, sans espace ni virgule.');
});

it('enregistre les canaux, le visuel et les zones de dépose (AD-04)', function () {
    Storage::fake('public');
    $event = draftEvent();

    Livewire::test(PublicationStep::class, ['event' => $event])
        ->set('channels', ['web', 'app', 'pdv'])
        ->call('saveChannels')
        ->assertHasErrors('channels.2')
        ->set('channels', ['web', 'whatsapp'])
        ->set('visual', UploadedFile::fake()->image('affiche.jpg'))
        ->call('saveChannels')
        ->assertHasNoErrors()
        ->call('createZone')
        ->set('zone_name', 'Parking P5 · porte Est')
        ->set('zone_usage', 'reprise')
        ->set('zone_time', '00:30')
        ->set('zone_latitude', '5.4915')
        ->set('zone_longitude', '-4.0760')
        ->call('saveZone')
        ->assertHasNoErrors();

    $event->refresh();

    expect($event->channels)->toBe(['web', 'whatsapp'])
        ->and($event->visual_path)->not->toBeNull()
        ->and($event->dropZones()->sole()->scheduled_at->toDateTimeString())->toBe($event->starts_at->copy()->addDay()->toDateString().' 00:30:00');

    Storage::disk('public')->assertExists($event->visual_path);
});

it('laisse l\'admin modifier informations, points et grille à tout moment, même en vente', function () {
    $event = eventOnSale();
    $event->update(['transport_lead_id' => userWithRole(Role::TransportLead, ['promoter_id' => $event->promoter_id])->id]);

    Livewire::test(InformationStep::class, ['event' => $event->fresh()])
        ->set('name', 'Nouveau nom')
        ->set('end_time', '23:30')
        ->call('save')
        ->assertHasNoErrors();

    Livewire::test(BoardingPointsStep::class, ['event' => $event->fresh()])
        ->call('edit', $event->boardingPoints->first()->id)
        ->set('place', 'Gare Siporex (quai 2)')
        ->call('save')
        ->assertHasNoErrors();

    Livewire::test(PricingStep::class, ['event' => $event->fresh()])
        ->set('prices.aller_retour.1.standard', '3200')
        ->set('prices.aller_retour.2.standard', '3500')
        ->call('save')
        ->assertHasNoErrors();

    $event->refresh();

    expect($event->name)->toBe('Nouveau nom')
        ->and($event->status)->toBe(EventStatus::OnSale)
        ->and($event->ends_at->format('H:i'))->toBe('23:30')
        ->and($event->boardingPoints()->first()->place)->toBe('Gare Siporex (quai 2)')
        ->and($event->prices()->where('pass_type', PassType::RoundTrip)->where('zone', 1)->value('price'))->toBe(3200);
});

it('garde la compagnie une fois l\'événement proposé ou accepté', function () {
    $event = draftEvent(['status' => EventStatus::Accepted]);
    $other = Company::factory()->create();

    Livewire::test(InformationStep::class, ['event' => $event])
        ->assertSee('Fixée : l&#039;événement a été proposé ou accepté', false)
        ->set('company_id', $other->id)
        ->call('save')
        ->assertHasErrors('company_id');

    expect($event->fresh()->company_id)->not->toBe($other->id);
});

it('protège les ventes : point avec commandes non supprimable, offre vendue non désactivable', function () {
    $event = eventOnSale();
    $point = $event->boardingPoints->first();
    Order::factory()->create(['customer_id' => Customer::factory(), 'event_id' => $event->id, 'boarding_point_id' => $point->id]);
    $event->offers()->create(['offer' => Offer::Premium]);
    $event->prices()->create(['zone' => 1, 'offer' => Offer::Premium, 'pass_type' => PassType::RoundTrip, 'price' => 5000]);

    Livewire::test(BoardingPointsStep::class, ['event' => $event])
        ->assertSee('Des Pass sont déjà vendus')
        ->call('delete', $point->id)
        ->assertDispatched('notify');

    expect($point->fresh())->not->toBeNull();

    Livewire::test(PricingStep::class, ['event' => $event->fresh()])
        ->set('activeOffers', ['premium'])
        ->call('save')
        ->assertHasErrors('activeOffers')
        ->set('activeOffers', ['standard'])
        ->call('save')
        ->assertHasNoErrors();

    expect($event->offers()->pluck('offer')->map->value->all())->toBe(['standard']);
});

it('laisse l\'admin fixer bus × places par offre, même en vente, sans descendre sous les places vendues', function () {
    $event = eventOnSale(seats: 10);
    paidOrder($event, 4);
    $offer = $event->offers()->first();

    Livewire::test(OfferCapacity::class, ['event' => $event])
        ->assertSet("capacity.{$offer->id}.bus_count", '1')
        ->assertSee('Bus et places par offre')
        ->set("capacity.{$offer->id}.seats_per_bus", '')
        ->call('save')
        ->assertHasErrors("capacity.{$offer->id}.seats_per_bus")
        ->set("capacity.{$offer->id}.seats_per_bus", '10')
        ->set("capacity.{$offer->id}.bus_count", '')
        ->call('save')
        ->assertHasErrors("capacity.{$offer->id}.bus_count")
        ->set("capacity.{$offer->id}.bus_count", '3')
        ->set("capacity.{$offer->id}.seats_per_bus", '50')
        ->assertSee('Non enregistré · actuel : 1 × 10 = 10')
        ->call('save')
        ->assertDontSee('Non enregistré')
        ->assertHasNoErrors()
        ->assertDispatched('event-updated');

    expect($offer->fresh()->capacity())->toBe(150);
});

it('refuse une capacité inférieure aux places déjà vendues', function () {
    $event = eventOnSale(seats: 10);
    $offer = $event->offers()->first();
    $offer->update(['bus_count' => 2]);
    paidOrder($event, 8);
    paidOrder($event, 7);

    Livewire::test(OfferCapacity::class, ['event' => $event])
        ->set("capacity.{$offer->id}.bus_count", '1')
        ->call('save')
        ->assertHasErrors("capacity.{$offer->id}.bus_count")
        ->assertSee('15 places déjà vendues', false)
        ->set("capacity.{$offer->id}.bus_count", '')
        ->set("capacity.{$offer->id}.seats_per_bus", '')
        ->call('save')
        ->assertHasErrors("capacity.{$offer->id}.bus_count");

    expect($offer->fresh()->capacity())->toBe(20);
});

it('propose la capacité des lignes par défaut de la compagnie', function () {
    $event = draftEvent();
    $offer = $event->offers()->create(['offer' => Offer::Standard]);
    $point = $event->boardingPoints()->create([
        'commune' => 'Yopougon', 'commune_code' => 'YOP', 'place' => 'Gare Siporex', 'location' => Point::makeGeodetic(5.3446, -4.0802),
        'distance_km' => 12, 'zone' => 1, 'departure_at' => $event->starts_at->copy()->subHours(2), 'return_departure_at' => $event->ends_at->copy()->addMinutes(30), 'travel_minutes' => 30,
    ]);
    $line = $event->company->lines()->create([
        'commune_code' => 'YOP', 'place' => 'Gare Siporex', 'location' => Point::makeGeodetic(5.3446, -4.0802),
        'bus_counts' => ['standard' => 4, 'premium' => 0, 'gold' => 0],
    ]);
    $point->update(['company_line_id' => $line->id]);

    Livewire::test(OfferCapacity::class, ['event' => $event])
        ->assertSee('Lignes par défaut de la compagnie : 4 bus × 50 places = 200')
        ->call('applySuggestion', $offer->id)
        ->assertSet("capacity.{$offer->id}.bus_count", '4')
        ->assertSet("capacity.{$offer->id}.seats_per_bus", '50')
        ->call('save')
        ->assertHasNoErrors();

    expect($offer->fresh()->capacity())->toBe(200);
});

it('affiche les 5 onglets de configuration', function (int $step, string $text) {
    $event = draftEvent();

    $this->get(route('admin.events.edit', ['event' => $event, 'etape' => $step]))->assertOk()->assertSee($text);
})->with([[1, 'Nom de l\'événement'], [2, 'Ajouter un point'], [3, 'Offres proposées'], [4, 'Canaux de vente'], [5, 'Bus et places par offre']]);

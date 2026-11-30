<?php

use App\Enums\Offer;
use App\Enums\Role;
use App\Livewire\Admin\Events\PricingStep;
use App\Livewire\Admin\OffersTable;
use App\Models\Event;
use App\Models\OfferSetting;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(userWithRole(Role::Operator));
});

function offerSetting(Offer $offer): OfferSetting
{
    return OfferSetting::query()->where('code', $offer)->sole();
}

it('crée les réglages des trois offres avec les textes d\'origine', function () {
    expect(Offer::Premium->label())->toBe('Premium')
        ->and(Offer::Premium->tagline())->toBe('Plus de confort à bord')
        ->and(Offer::ordered())->toBe([Offer::Standard, Offer::Premium, Offer::Gold]);
});

it('laisse l\'admin renommer, décrire et réordonner une offre, repris partout', function () {
    $gold = offerSetting(Offer::Gold);

    Livewire::test(OffersTable::class)
        ->assertSee('Gold')
        ->call('edit', $gold->id)
        ->set('name', 'Gold VIP')
        ->set('description', 'Siège réservé et collation offerte')
        ->set('position', '0')
        ->call('save')
        ->assertHasNoErrors();

    expect(Offer::Gold->label())->toBe('Gold VIP')
        ->and(Offer::Gold->tagline())->toBe('Siège réservé et collation offerte')
        ->and(Offer::ordered()[0])->toBe(Offer::Gold);

    $event = eventOnSale();
    $event->offers()->create(['offer' => Offer::Gold, 'bus_count' => 1, 'seats_per_bus' => 20]);
    $event->prices()->create(['zone' => 1, 'offer' => Offer::Gold, 'pass_type' => 'aller_retour', 'price' => 9000]);

    $offers = $this->getJson("/api/v1/events/{$event->id}")->assertOk()->json('data.offers');

    expect($offers[0])->toMatchArray(['offer' => 'gold', 'label' => 'Gold VIP', 'tagline' => 'Siège réservé et collation offerte']);
});

it('ne propose plus une offre désactivée pour un nouvel événement, sans la retirer des événements existants', function () {
    $existing = eventOnSale();
    $existing->offers()->create(['offer' => Offer::Gold]);

    Livewire::test(OffersTable::class)
        ->call('edit', offerSetting(Offer::Gold)->id)
        ->set('is_active', false)
        ->call('save')
        ->assertHasNoErrors();

    expect(Offer::available())->toBe([Offer::Standard, Offer::Premium]);

    Livewire::test(PricingStep::class, ['event' => Event::factory()->create()])
        ->assertDontSee('Haut de gamme, places réservées')
        ->set('activeOffers', ['standard', 'gold'])
        ->call('save')
        ->assertHasErrors('activeOffers.1');

    Livewire::test(PricingStep::class, ['event' => $existing->fresh()])
        ->assertSee('Haut de gamme, places réservées');
});

it('garde au moins une offre active', function () {
    offerSetting(Offer::Premium)->update(['is_active' => false]);
    offerSetting(Offer::Gold)->update(['is_active' => false]);

    Livewire::test(OffersTable::class)
        ->call('edit', offerSetting(Offer::Standard)->id)
        ->set('is_active', false)
        ->call('save')
        ->assertHasErrors('is_active');

    expect(Offer::Standard->isActive())->toBeTrue();
});

it('réserve la page Offres à la gestion des événements', function () {
    $this->get('/admin/offres')->assertOk()->assertSee('Offres');

    $this->actingAs(userWithRole(Role::Commercial))->get('/admin/offres')->assertForbidden();
});

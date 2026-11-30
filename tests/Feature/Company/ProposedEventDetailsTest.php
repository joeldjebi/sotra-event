<?php

use App\Enums\EventStatus;
use App\Enums\Role;
use App\Livewire\Company\EventDetail;
use App\Livewire\Company\ProposedEvents;
use App\Models\Event;
use Livewire\Livewire;

it('montre à la compagnie tout le détail de l\'événement proposé sur une page entière', function () {
    $event = eventOnSale(attributes: ['status' => EventStatus::Proposed, 'description' => 'Finale de la coupe, 40 000 spectateurs attendus.', 'commission_rate' => '15.00']);
    $this->actingAs(userWithRole(Role::Commercial, ['company_id' => $event->company_id]));

    Livewire::test(ProposedEvents::class)->assertSee(route('company.events.show', ['eventId' => $event->id]));

    $this->get(route('company.events.show', ['eventId' => $event->id]))
        ->assertOk()
        ->assertSee($event->name);

    Livewire::test(EventDetail::class, ['eventId' => $event->id])
        ->assertSee([
            'Finale de la coupe, 40 000 spectateurs attendus.',
            $event->venue->name,
            'Application mobile',
            'Gare Siporex', '12,0 km', '15:30', '15:45', '23:30',
            'Aller-retour', 'Aller simple', '3 000', '2 000',
            'Parking P5 · porte Est', 'Reprise retour',
            '1 bus × 10 places = 10',
            '85 % du prix du Pass', '2 550 FCFA à la compagnie',
            'Pass vendus', 'Pas encore générées',
            $event->promoter->name,
        ]);
});

it('laisse la compagnie négocier depuis la page de l\'événement', function () {
    $event = eventOnSale();
    $event->update(['status' => EventStatus::Proposed]);
    $this->actingAs(userWithRole(Role::Commercial, ['company_id' => $event->company_id]));

    Livewire::test(EventDetail::class, ['eventId' => $event->id])
        ->set('subject', 'tarifs')
        ->set('message', 'Nous proposons 3 500 FCFA en zone 1.')
        ->call('negotiate')
        ->assertHasNoErrors();

    expect($event->fresh()->status)->toBe(EventStatus::Negotiating);
});

it('ne montre pas le détail d\'un événement d\'une autre compagnie ni d\'un brouillon', function () {
    $other = eventOnSale(attributes: ['status' => EventStatus::Proposed]);
    $draft = Event::factory()->create(['status' => EventStatus::Draft]);
    $this->actingAs(userWithRole(Role::Commercial, ['company_id' => $draft->company_id]));

    $this->get(route('company.events.show', ['eventId' => $other->id]))->assertNotFound();
    $this->get(route('company.events.show', ['eventId' => $draft->id]))->assertNotFound();
});

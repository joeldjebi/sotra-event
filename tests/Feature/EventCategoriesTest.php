<?php

use App\Enums\EventStatus;
use App\Enums\Offer;
use App\Enums\Role;
use App\Livewire\Admin\EventCategoriesTable;
use App\Livewire\Admin\Events\InformationStep;
use App\Models\Company;
use App\Models\Event;
use App\Models\EventCategory;
use Livewire\Livewire;

it('crée les catégories de départ et range les événements existants dans « Autre »', function () {
    expect(EventCategory::query()->orderBy('position')->pluck('slug')->all())
        ->toBe(['concert', 'football', 'festival', 'spectacle', 'conference', 'autre']);
});

it('permet à l\'admin de gérer les catégories', function () {
    $this->actingAs(userWithRole(Role::Operator));
    $used = EventCategory::query()->where('slug', 'concert')->sole();
    Event::factory()->create(['event_category_id' => $used->id]);

    Livewire::test(EventCategoriesTable::class)
        ->assertSee('Football')
        ->call('create')
        ->set('name', 'Basket-ball')
        ->call('save')
        ->assertHasNoErrors()
        ->call('create')
        ->set('name', 'basket ball')
        ->call('save')
        ->assertHasErrors('name')
        ->call('delete', $used->id)
        ->assertDispatched('notify')
        ->call('toggleActive', $used->id);

    expect(EventCategory::query()->where('slug', 'basket-ball')->exists())->toBeTrue()
        ->and($used->fresh())->not->toBeNull()
        ->and($used->fresh()->is_active)->toBeFalse();

    $unused = EventCategory::query()->where('slug', 'basket-ball')->sole();
    Livewire::test(EventCategoriesTable::class)->call('delete', $unused->id);
    expect($unused->fresh())->toBeNull();

    $this->actingAs(userWithRole(Role::Commercial, ['company_id' => Company::factory()->create()->id]));
    $this->get(route('admin.categories'))->assertForbidden();
});

it('exige une catégorie active pour un événement', function () {
    $this->actingAs(userWithRole(Role::Operator));
    $inactive = EventCategory::factory()->create(['is_active' => false]);
    $event = Event::factory()->create();

    Livewire::test(InformationStep::class, ['event' => $event])
        ->set('event_category_id', null)
        ->call('save')
        ->assertHasErrors(['event_category_id' => 'required'])
        ->set('event_category_id', $inactive->id)
        ->call('save')
        ->assertHasErrors('event_category_id')
        ->assertDontSee($inactive->name);
});

it('liste les catégories actives avec le nombre d\'événements en vente dans l\'application', function () {
    $concert = EventCategory::query()->where('slug', 'concert')->sole();
    eventOnSale(attributes: ['event_category_id' => $concert->id])->update(['starts_at' => now()->addDays(5)->setTime(18, 0), 'ends_at' => now()->addDays(5)->setTime(23, 0)]);
    Event::factory()->create(['event_category_id' => $concert->id, 'status' => EventStatus::Draft]);
    EventCategory::factory()->create(['name' => 'Cachée', 'is_active' => false]);

    $categories = collect($this->getJson('/api/v1/categories')->assertOk()->json('data'));

    expect($categories->firstWhere('slug', 'concert')['events_count'])->toBe(1)
        ->and($categories->firstWhere('slug', 'football')['events_count'])->toBe(0)
        ->and($categories->pluck('name'))->not->toContain('Cachée')
        ->and(array_keys($categories->first()))->toBe(['id', 'name', 'slug', 'events_count']);
});

it('filtre la liste des événements avec des filtres facultatifs combinables', function () {
    $concert = EventCategory::query()->where('slug', 'concert')->sole();
    $football = EventCategory::query()->where('slug', 'football')->sole();
    $day = now()->addDays(10)->setTime(18, 0);

    $a = eventOnSale(attributes: ['name' => 'Concert A', 'event_category_id' => $concert->id, 'featured' => true]);
    $a->update(['starts_at' => $day, 'ends_at' => $day->copy()->setTime(23, 0)]);
    $b = eventOnSale(attributes: ['name' => 'Match B', 'event_category_id' => $football->id]);
    $b->update(['starts_at' => $day->copy()->addDays(10), 'ends_at' => $day->copy()->addDays(10)->setTime(23, 0)]);
    $b->boardingPoints()->update(['commune_code' => 'ABO', 'commune' => 'Abobo']);
    $b->offers()->create(['offer' => Offer::Premium]);
    $b->prices()->update(['price' => 5000]);

    $names = fn (array $query) => collect($this->getJson('/api/v1/events?'.http_build_query($query))->assertOk()->json('data'))->pluck('name')->sort()->values()->all();

    expect($names([]))->toBe(['Concert A', 'Match B'])
        ->and($names(['category' => 'football']))->toBe(['Match B'])
        ->and($names(['category' => (string) $concert->id]))->toBe(['Concert A'])
        ->and($names(['date_from' => $day->copy()->addDay()->toDateString()]))->toBe(['Match B'])
        ->and($names(['date_to' => $day->toDateString()]))->toBe(['Concert A'])
        ->and($names(['commune' => 'abo']))->toBe(['Match B'])
        ->and($names(['venue_id' => $a->venue_id]))->toBe(['Concert A'])
        ->and($names(['offer' => 'premium']))->toBe(['Match B'])
        ->and($names(['max_price' => 2500]))->toBe(['Concert A'])
        ->and($names(['featured' => 1]))->toBe(['Concert A'])
        ->and($names(['category' => 'concert', 'commune' => 'ABO']))->toBe([]);

    $this->getJson('/api/v1/events?category=concert')->assertJsonPath('data.0.category', ['id' => $concert->id, 'name' => 'Concert', 'slug' => 'concert']);
    $this->getJson('/api/v1/events?offer=platine&date_from=demain')->assertUnprocessable()->assertJsonValidationErrors(['offer', 'date_from']);
});

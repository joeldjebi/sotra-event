<?php

use App\Enums\BusCategory;
use App\Enums\BusStatus;
use App\Enums\BusType;
use App\Enums\EventStatus;
use App\Enums\Offer;
use App\Enums\Role;
use App\Enums\StaffRole;
use App\Livewire\Admin\Events\OfferCapacity;
use App\Livewire\Company\BusesTable;
use App\Livewire\Company\DepotsTable;
use App\Livewire\Company\TransportPlan;
use App\Models\Bus;
use App\Models\Company;
use App\Models\Depot;
use App\Models\Event;
use App\Models\OfferSetting;
use App\Models\Staff;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->actingAs(userWithRole(Role::Operations, ['company_id' => $this->company->id]));
});

it('ajoute un bus à la flotte de sa compagnie', function () {
    Livewire::test(BusesTable::class)
        ->call('create')
        ->set('number', '12')
        ->set('plate', '1234  ab 01')
        ->set('capacity', '50')
        ->call('save')
        ->assertHasNoErrors();

    $bus = Bus::query()->sole();

    expect($bus->company_id)->toBe($this->company->id)
        ->and($bus->plate)->toBe('1234 AB 01')
        ->and($bus->status)->toBe(BusStatus::InService);
});

it('refuse un numéro de parc déjà utilisé dans la compagnie', function () {
    Bus::factory()->for($this->company)->create(['number' => '12']);

    Livewire::test(BusesTable::class)
        ->call('create')
        ->set('number', '12')
        ->set('plate', 'NEW 01')
        ->call('save')
        ->assertHasErrors('number');
});

it('n\'affiche pas les bus d\'une autre compagnie et refuse de les modifier', function () {
    $foreign = Bus::factory()->create(['number' => '999']);

    Livewire::test(BusesTable::class)->assertDontSee('Bus 999');

    Livewire::test(BusesTable::class)->call('edit', $foreign->id)->assertNotFound();
});

it('refuse un dépôt d\'une autre compagnie', function () {
    $foreignDepot = Depot::factory()->create();

    Livewire::test(BusesTable::class)
        ->call('create')
        ->set('number', '1')
        ->set('plate', 'AA 1')
        ->set('depot_id', $foreignDepot->id)
        ->call('save')
        ->assertHasErrors('depot_id');
});

it('importe la flotte depuis un CSV', function () {
    Depot::factory()->for($this->company)->create(['name' => 'Dépôt de Yopougon']);
    $csv = "numero,immatriculation,capacite,gamme,statut,depot\n"
        ."12,1201 AB 01,50,Standard,En service,Dépôt de Yopougon\n"
        ."41,4101 AB 01,50,premium,Réserve,\n";

    Livewire::test(BusesTable::class)
        ->call('openImport')
        ->set('importFile', UploadedFile::fake()->createWithContent('flotte.csv', $csv))
        ->call('import')
        ->assertSet('importErrors', [])
        ->assertSet('showImport', false);

    expect(Bus::query()->count())->toBe(2)
        ->and(Bus::query()->where('number', '41')->sole()->status)->toBe(BusStatus::Reserve)
        ->and(Bus::query()->where('number', '12')->sole()->depot_id)->not->toBeNull();
});

it('n\'importe rien si une ligne est en erreur et signale les lignes', function () {
    $csv = "numero,immatriculation,capacite,gamme,statut,depot\n"
        ."12,1201 AB 01,50,Standard,En service,\n"
        ."13,1301 AB 01,5,Platine,En service,Inconnu\n";

    $component = Livewire::test(BusesTable::class)
        ->set('importFile', UploadedFile::fake()->createWithContent('flotte.csv', $csv))
        ->call('import');

    expect(Bus::query()->count())->toBe(0)
        ->and(implode(' ', $component->get('importErrors')))->toContain('Ligne 3');
});

it('crée un dépôt localisé', function () {
    Livewire::test(DepotsTable::class)
        ->call('create')
        ->set('name', 'Dépôt de Yopougon')
        ->set('latitude', '5.3364')
        ->set('longitude', '-4.0756')
        ->call('save')
        ->assertHasNoErrors();

    expect(Depot::query()->sole()->location)->not->toBeNull();
});

it('enregistre le type, les équipements, la marque, le modèle et l\'année d\'un bus', function () {
    Livewire::test(BusesTable::class)
        ->call('create')
        ->set('number', '7')
        ->set('plate', '0707 AB 01')
        ->set('capacity', '30')
        ->set('category', 'gold')
        ->set('type', 'autocar')
        ->set('features', ['pmr', 'climatisation'])
        ->set('brand', 'Mercedes')
        ->set('model', 'Tourismo')
        ->set('year', '2021')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Autocar')
        ->assertSee('Climatisation · Accès PMR')
        ->assertSee('Mercedes Tourismo · 2021');

    $bus = Bus::query()->sole();

    expect($bus->type)->toBe(BusType::Coach)
        ->and($bus->features)->toBe(['climatisation', 'pmr'])
        ->and($bus->year)->toBe(2021);

    Livewire::test(BusesTable::class)
        ->call('edit', $bus->id)
        ->set('features', ['jacuzzi'])
        ->set('year', '1950')
        ->call('save')
        ->assertHasErrors(['features.0', 'year']);
});

it('importe le type et les équipements, sans effacer ceux d\'un bus quand la colonne est vide', function () {
    $existing = Bus::factory()->for($this->company)->create(['plate' => '4101 AB 01', 'features' => ['wifi'], 'type' => BusType::Midibus]);
    $csv = "numero,immatriculation,capacite,gamme,statut,depot,type,equipements,marque,modele,annee\n"
        ."12,1201 AB 01,90,Standard,En service,,Bus articulé,\"Climatisation; Prises USB\",Iveco,Urbanway,2018\n"
        ."41,4101 AB 01,30,premium,Réserve,,,,,,\n";

    Livewire::test(BusesTable::class)
        ->set('importFile', UploadedFile::fake()->createWithContent('flotte.csv', $csv))
        ->call('import')
        ->assertSet('importErrors', []);

    $articulated = Bus::query()->where('number', '12')->sole();

    expect($articulated->type)->toBe(BusType::Articulated)
        ->and($articulated->features)->toBe(['climatisation', 'usb'])
        ->and($articulated->vehicleDescription())->toBe('Iveco Urbanway · 2018')
        ->and($existing->fresh()->features)->toBe(['wifi'])
        ->and($existing->fresh()->type)->toBe(BusType::Midibus);

    $csv = "numero,immatriculation,capacite,gamme,statut,depot,type,equipements\n13,1301 AB 01,50,Standard,,,Trolleybus,Jacuzzi\n";
    $component = Livewire::test(BusesTable::class)
        ->set('importFile', UploadedFile::fake()->createWithContent('flotte.csv', $csv))
        ->call('import');

    expect(implode(' ', $component->get('importErrors')))->toContain('type « Trolleybus » inconnu');
});

it('nomme la gamme des bus comme l\'offre réglée par l\'admin', function () {
    OfferSetting::query()->where('code', 'gold')->update(['name' => 'Gold VIP']);
    OfferSetting::flushCache();

    expect(BusCategory::Gold->label())->toBe('Gold VIP');
});

it('avertit quand les bus demandés dépassent la flotte de la compagnie, sans bloquer', function () {
    Bus::factory()->for($this->company)->count(2)->create(['category' => BusCategory::Premium, 'capacity' => 40]);
    Bus::factory()->for($this->company)->create(['category' => BusCategory::Premium, 'status' => BusStatus::OutOfService]);
    $event = Event::factory()->create(['company_id' => $this->company->id, 'status' => EventStatus::Accepted]);
    $premium = $event->offers()->create(['offer' => Offer::Premium]);
    $gold = $event->offers()->create(['offer' => Offer::Gold]);

    Livewire::test(TransportPlan::class)
        ->set("capacity.{$premium->id}", ['bus_count' => '3', 'seats_per_bus' => '50'])
        ->set("capacity.{$gold->id}", ['bus_count' => '1', 'seats_per_bus' => '30'])
        ->assertSee("3 bus demandés, mais la flotte de {$this->company->name} n'en compte que 2 en Premium")
        ->assertSee('50 places par bus, mais les bus Premium de la flotte en ont 40 au plus.')
        ->assertSee('Aucun bus Gold en service ou en réserve')
        ->call('save', $event->id)
        ->assertHasNoErrors();

    expect($premium->fresh()->capacity())->toBe(150);

    $this->actingAs(userWithRole(Role::Operator));

    Livewire::test(OfferCapacity::class, ['event' => $event])
        ->set("capacity.{$premium->id}.bus_count", '2')
        ->set("capacity.{$premium->id}.seats_per_bus", '40')
        ->assertDontSee('en Premium (en service ou en réserve)')
        ->set("capacity.{$premium->id}.bus_count", '5')
        ->assertSee('5 bus demandés');
});

it('signale une flotte pas encore saisie, avec un lien pour la renseigner', function () {
    $event = Event::factory()->create(['company_id' => $this->company->id, 'status' => EventStatus::Accepted]);
    $standard = $event->offers()->create(['offer' => Offer::Standard, 'bus_count' => 4, 'seats_per_bus' => 50]);

    Livewire::test(TransportPlan::class)
        ->assertSee("{$this->company->name} n'a pas encore saisi sa flotte : le nombre de bus ne peut pas être vérifié.")
        ->assertSee(route('company.assignments.fleet'));

    $this->actingAs(userWithRole(Role::SuperAdmin));

    Livewire::test(OfferCapacity::class, ['event' => $event])
        ->assertSee('pas encore saisi sa flotte')
        ->assertSee(route('admin.companies.fleet', ['companyId' => $this->company->id]));

    expect($standard->fresh()->capacity())->toBe(200);
});

it('laisse l\'admin renseigner et importer la flotte d\'une compagnie', function () {
    $this->actingAs(userWithRole(Role::SuperAdmin));
    $depot = Depot::factory()->for($this->company)->create(['name' => 'Dépôt de Yopougon']);
    $foreign = Bus::factory()->create(['number' => '999']);

    $this->get(route('admin.companies.fleet', ['companyId' => $this->company->id]))
        ->assertOk()
        ->assertSee($this->company->name)
        ->assertDontSee('Bus 999');

    Livewire::test(BusesTable::class, ['companyId' => $this->company->id])
        ->call('create')
        ->set('number', '12')
        ->set('plate', '1201 AB 01')
        ->set('depot_id', $depot->id)
        ->call('save')
        ->assertHasNoErrors()
        ->call('edit', $foreign->id)
        ->assertNotFound();

    $csv = "numero,immatriculation,capacite,gamme,statut,depot\n41,4101 AB 01,50,premium,Réserve,Dépôt de Yopougon\n";

    Livewire::test(BusesTable::class, ['companyId' => $this->company->id])
        ->set('importFile', UploadedFile::fake()->createWithContent('flotte.csv', $csv))
        ->call('import')
        ->assertSet('importErrors', []);

    expect(Bus::query()->where('company_id', $this->company->id)->pluck('number')->sort()->values()->all())->toBe(['12', '41']);

    $this->actingAs(userWithRole(Role::Commercial, ['company_id' => $this->company->id]))
        ->get(route('admin.companies.fleet', ['companyId' => $this->company->id]))
        ->assertForbidden();
});

it('garde une compagnie sur sa propre flotte, même avec l\'identifiant d\'une autre', function () {
    $other = Company::factory()->create();

    Livewire::test(BusesTable::class, ['companyId' => $other->id])
        ->assertSet('companyId', $this->company->id);
});

it('rattache à chaque bus son convoyeur et son chauffeur habituels, un seul bus par personne', function () {
    $bus12 = Bus::factory()->create(['company_id' => $this->company->id, 'number' => '12']);
    $bus40 = Bus::factory()->create(['company_id' => $this->company->id, 'number' => '40']);
    $konan = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->company->id, 'first_name' => 'Konan', 'last_name' => 'Yao']);
    $driver = Staff::factory()->role(StaffRole::Driver)->create(['company_id' => $this->company->id]);
    $other = Staff::factory()->role(StaffRole::Conveyor)->create();

    Livewire::test(BusesTable::class)
        ->call('setCrew', $bus12->id, 'conveyor_id', (string) $konan->id)
        ->call('setCrew', $bus12->id, 'driver_id', (string) $driver->id)
        ->call('setCrew', $bus40->id, 'conveyor_id', (string) $konan->id)
        ->call('setCrew', $bus12->id, 'driver_id', (string) $konan->id)
        ->call('setCrew', $bus40->id, 'driver_id', (string) $other->id);

    expect($bus40->fresh()->conveyor_id)->toBe($konan->id)
        ->and($bus12->fresh()->conveyor_id)->toBeNull()
        ->and($bus12->fresh()->driver_id)->toBe($driver->id)
        ->and($bus40->fresh()->driver_id)->toBeNull();
});

it('prévient que le convoyeur habituel n\'a pas de mission tant que le bus n\'est sur aucun départ', function () {
    $bus = Bus::factory()->create(['company_id' => $this->company->id, 'number' => '15']);
    $konan = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->company->id, 'first_name' => 'Konan', 'last_name' => 'Yao']);

    Livewire::test(BusesTable::class)
        ->call('setCrew', $bus->id, 'conveyor_id', (string) $konan->id)
        ->assertDispatched('notify', fn (string $event, array $params): bool => str_contains($params['message'], 'Aucun départ à venir n\'utilise encore ce bus'));
});

<?php

use App\Enums\Role;
use App\Livewire\Admin\Documentation;
use App\Livewire\Company\DepotsTable;
use App\Livewire\Company\DevicesTable;
use App\Livewire\Company\StaffTable;
use App\Models\Bus;
use App\Models\Company;
use App\Models\Depot;
use App\Models\Device;
use App\Models\Event;
use App\Models\Staff;
use App\Models\TechTeam;
use App\Services\CompanyReadiness;
use Clickbar\Magellan\Data\Geometries\Point;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['name' => 'Transports Ivoire']);
    $this->actingAs(userWithRole(Role::SuperAdmin));
});

it('affiche le guide et l\'état de chaque compagnie avec un lien vers ce qui manque', function () {
    Livewire::test(Documentation::class)
        ->assertSee('Créer un événement complet')
        ->assertSee('Rendre une compagnie opérationnelle')
        ->assertSee('Transports Ivoire')
        ->assertSee('Aucun bus : les affectations et le contrôle de la flotte sont impossibles.')
        ->assertSee(route('admin.companies.fleet', ['companyId' => $this->company->id]))
        ->assertSee(route('admin.companies.depots', ['companyId' => $this->company->id]));

    $this->get(route('admin.documentation'))->assertOk()->assertSee('Documentation');
});

it('montre les points manquants des événements en préparation avec l\'étape à corriger', function () {
    $event = Event::factory()->create(['company_id' => $this->company->id, 'name' => 'Festival des lagunes']);

    Livewire::test(Documentation::class)
        ->assertSee('Festival des lagunes')
        ->assertSee('Ajoutez au moins un point d\'embarquement.')
        ->assertSee(route('admin.events.edit', ['event' => $event, 'etape' => 2]));
});

it('reconnaît une compagnie opérationnelle', function () {
    $readiness = app(CompanyReadiness::class);
    expect($readiness->isOperational($this->company))->toBeFalse();

    $this->company->update(['contract_reference' => 'C-2026-01', 'payout_method' => 'virement', 'payout_details' => ['iban' => 'CI00'], 'seats_per_bus' => ['standard' => 50, 'premium' => 40, 'gold' => 30]]);
    userWithRole(Role::CompanyAdmin, ['company_id' => $this->company->id]);
    $this->company->lines()->create(['commune_code' => 'YOP', 'place' => 'Siporex', 'location' => Point::makeGeodetic(5.34, -4.08), 'bus_counts' => ['standard' => 2]]);
    Depot::factory()->for($this->company)->create();
    Bus::factory()->for($this->company)->create();
    Staff::factory()->for($this->company)->create(['role' => 'chauffeur']);
    Staff::factory()->for($this->company)->create(['role' => 'convoyeur']);
    TechTeam::factory()->for($this->company)->create();
    Device::factory()->for($this->company)->create();

    $failing = collect($readiness->checks($this->company->fresh()))->reject(fn (array $check) => $check['ok'])->pluck('key')->all();

    expect($failing)->toBe([]);
});

it('laisse l\'admin gérer dépôts, personnel et terminaux d\'une compagnie, et seulement d\'elle', function () {
    $other = Company::factory()->create();
    Depot::factory()->for($other)->create(['name' => 'Dépôt étranger']);

    foreach (['depots', 'staff', 'tech-teams', 'devices'] as $page) {
        $this->get(route("admin.companies.{$page}", ['companyId' => $this->company->id]))->assertOk()->assertSee('Transports Ivoire');
    }

    Livewire::test(DepotsTable::class, ['companyId' => $this->company->id])
        ->assertDontSee('Dépôt étranger')
        ->call('create')
        ->set('name', 'Dépôt de Yopougon')
        ->set('latitude', '5.3364')
        ->set('longitude', '-4.0756')
        ->call('save')
        ->assertHasNoErrors();

    Livewire::test(StaffTable::class, ['companyId' => $this->company->id])
        ->call('create')
        ->set('role', 'convoyeur')
        ->set('first_name', 'Moussa')
        ->set('last_name', 'Bamba')
        ->set('phone', '0700000009')
        ->set('password', '40718263')
        ->call('save')
        ->assertHasNoErrors();

    Livewire::test(DevicesTable::class, ['companyId' => $this->company->id])
        ->call('create')
        ->set('serial_number', 'PDA-001')
        ->set('label', 'PDA 1')
        ->call('save')
        ->assertHasNoErrors();

    expect(Depot::query()->withoutGlobalScopes()->where('name', 'Dépôt de Yopougon')->sole()->company_id)->toBe($this->company->id)
        ->and(Staff::query()->withoutGlobalScopes()->sole()->company_id)->toBe($this->company->id)
        ->and(Device::query()->withoutGlobalScopes()->sole()->company_id)->toBe($this->company->id)
        ->and(Depot::query()->count())->toBe(2);
});

it('réserve la gestion des éléments d\'une compagnie à l\'admin des compagnies', function () {
    $this->actingAs(userWithRole(Role::Commercial, ['company_id' => $this->company->id]))
        ->get(route('admin.companies.depots', ['companyId' => $this->company->id]))
        ->assertForbidden();
});

<?php

use App\Enums\DeviceStatus;
use App\Enums\Role;
use App\Enums\StaffRole;
use App\Livewire\Company\DevicesTable;
use App\Livewire\Company\StaffTable;
use App\Livewire\Company\TechTeamsTable;
use App\Models\Company;
use App\Models\Device;
use App\Models\SmsMessage;
use App\Models\Staff;
use App\Models\TechTeam;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->actingAs(userWithRole(Role::Operations, ['company_id' => $this->company->id]));
});

it('ajoute un convoyeur avec un téléphone normalisé', function () {
    Livewire::test(StaffTable::class)
        ->call('create')
        ->set('role', 'convoyeur')
        ->set('first_name', 'Moussa')
        ->set('last_name', 'Bamba')
        ->set('phone', '07 00 00 00 01')
        ->call('save')
        ->assertHasNoErrors();

    expect(Staff::query()->sole())
        ->phone->toBe('+2250700000001')
        ->company_id->toBe($this->company->id);
});

it('refuse un téléphone déjà attribué, même dans une autre compagnie', function () {
    Staff::factory()->create(['phone' => '+2250700000001']);

    Livewire::test(StaffTable::class)
        ->call('create')
        ->set('first_name', 'A')
        ->set('last_name', 'B')
        ->set('phone', '0700000001')
        ->call('save')
        ->assertHasErrors('phone');
});

it('révoque l\'accès mobile d\'un membre désactivé', function () {
    $staff = Staff::factory()->for($this->company)->create();
    $staff->createToken('Pixel', ['conveyor']);

    Livewire::test(StaffTable::class)
        ->call('edit', $staff->id)
        ->set('is_active', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($staff->tokens()->count())->toBe(0);
});

it('importe le personnel et corrige le 0 initial supprimé par Excel', function () {
    $csv = "fonction,prenom,nom,telephone,matricule\n"
        ."Convoyeur,Moussa,Bamba,700000001,SOT-0001\n"
        ."technicien,Ibrahim,Traoré,+225 07 00 00 00 03,SOT-0003\n";

    Livewire::test(StaffTable::class)
        ->set('importFile', UploadedFile::fake()->createWithContent('personnel.csv', $csv))
        ->call('import')
        ->assertSet('importErrors', []);

    expect(Staff::query()->pluck('phone')->sort()->values()->all())->toBe(['+2250700000001', '+2250700000003'])
        ->and(Staff::query()->where('role', StaffRole::Technician)->count())->toBe(1);
});

it('compose une équipe technique avec ses techniciens', function () {
    $technicians = Staff::factory()->count(2)->for($this->company)->role(StaffRole::Technician)->create();
    $conveyor = Staff::factory()->for($this->company)->role(StaffRole::Conveyor)->create();

    Livewire::test(TechTeamsTable::class)
        ->call('create')
        ->set('code', 't3')
        ->set('members', $technicians->pluck('id')->map(fn ($id) => (string) $id)->all())
        ->call('save')
        ->assertHasNoErrors();

    $team = TechTeam::query()->sole();

    expect($team->code)->toBe('T3')
        ->and($team->members()->count())->toBe(2);

    Livewire::test(TechTeamsTable::class)
        ->call('edit', $team->id)
        ->set('members', [(string) $conveyor->id])
        ->call('save')
        ->assertHasErrors('members.0');
});

it('bloque un terminal et déconnecte la personne qui l\'utilise', function () {
    $conveyor = Staff::factory()->for($this->company)->create();
    $conveyor->createToken('PDA', ['conveyor']);
    $device = Device::factory()->for($this->company)->create(['staff_id' => $conveyor->id]);

    Livewire::test(DevicesTable::class)
        ->call('confirmBlock', $device->id)
        ->call('block')
        ->assertHasErrors('blocked_reason')
        ->set('blocked_reason', 'Perdu au stade')
        ->call('block')
        ->assertHasNoErrors();

    expect($device->fresh()->status)->toBe(DeviceStatus::Blocked)
        ->and($conveyor->tokens()->count())->toBe(0);

    Livewire::test(DevicesTable::class)->call('unblock', $device->id);
    expect($device->fresh()->status)->toBe(DeviceStatus::Active);
});

it('crée un convoyeur sans mot de passe et lui envoie une invitation par SMS', function () {
    $component = Livewire::test(StaffTable::class)
        ->call('create')
        ->set('role', 'convoyeur')
        ->set('first_name', 'Moussa')
        ->set('last_name', 'Bamba')
        ->set('phone', '0700000001')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Invitation à l\'app pro pour Moussa Bamba', false);

    $staff = Staff::query()->sole();
    $sms = SmsMessage::query()->where('to', '+2250700000001')->sole();

    expect($staff->password)->toBeNull()
        ->and($component->get('issuedCredentials.sms_sent'))->toBeTrue()
        ->and($sms->body)->toContain('ACCES TRANS Pro')->toContain('0700000001')->toContain('code vous sera envoyé par SMS');

    // Modification sans changement de numéro : pas de nouveau SMS ; nouveau numéro : nouvelle invitation.
    $component->call('edit', $staff->id)->set('first_name', 'Moussa K.')->call('save')->assertHasNoErrors();
    expect(SmsMessage::query()->count())->toBe(1);
    $component->call('edit', $staff->id)->set('phone', '0500000001')->call('save')->assertHasNoErrors();
    expect(SmsMessage::query()->where('to', '+2250500000001')->exists())->toBeTrue();
});

it('permet au convoyeur créé par sa compagnie de recevoir son code SMS et de se connecter', function () {
    Livewire::test(StaffTable::class)
        ->call('create')
        ->set('role', 'convoyeur')
        ->set('first_name', 'Moussa')
        ->set('last_name', 'Bamba')
        ->set('phone', '07 58 75 46 62')
        ->call('save')
        ->assertHasNoErrors();
    $staff = Staff::query()->sole();

    $this->postJson('/api/v1/auth/otp', ['phone' => '0758754662', 'audience' => 'staff'])
        ->assertStatus(202)
        ->assertJsonPath('code', 'OTP_SENT')
        ->assertJsonPath('message', 'Code envoyé par SMS au 07 58 75 46 62. Il est valable 5 minutes.');

    $sms = SmsMessage::query()->where('to', '+2250758754662')->latest('id')->firstOrFail();
    expect(preg_match('/\b(\d{6})\b/', $sms->body, $matches))->toBe(1);

    $this->postJson('/api/v1/auth/verify', ['phone' => '0758754662', 'audience' => 'staff', 'code' => $matches[1], 'device_name' => 'PDA'])
        ->assertOk()
        ->assertJsonPath('code', 'LOGGED_IN')
        ->assertJsonPath('message', 'Connexion réussie. Bienvenue Moussa !')
        ->assertJsonPath('data.abilities', ['conveyor'])
        ->assertJsonPath('data.user.id', $staff->id);

    expect($staff->fresh()->last_login_at)->not->toBeNull();
});

it('n\'invite pas un chauffeur (pas d\'accès à l\'app pro)', function () {
    Livewire::test(StaffTable::class)
        ->call('create')
        ->set('role', 'chauffeur')
        ->set('first_name', 'Koffi')
        ->set('last_name', 'Yao')
        ->set('phone', '0700000002')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('issuedCredentials', null);

    expect(SmsMessage::query()->count())->toBe(0);
});

it('renvoie l\'invitation d\'un membre par SMS', function () {
    $staff = Staff::factory()->for($this->company)->role(StaffRole::Technician)->create();

    Livewire::test(StaffTable::class)->call('resendInvitation', $staff->id)->assertSet('issuedCredentials.sms_sent', true);

    expect(SmsMessage::query()->where('to', $staff->phone)->exists())->toBeTrue();
});

it('interdit à la direction générale de renvoyer une invitation', function () {
    $staff = Staff::factory()->for($this->company)->create();
    $this->actingAs(userWithRole(Role::GeneralManagement, ['company_id' => $this->company->id]));

    Livewire::test(StaffTable::class)->call('resendInvitation', $staff->id)->assertForbidden();
});

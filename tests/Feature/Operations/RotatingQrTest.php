<?php

use App\Actions\Passes\TransferPass;
use App\Enums\Direction;
use App\Enums\StaffRole;
use App\Models\Mission;
use App\Models\Staff;
use App\Services\Operations\MissionPlanner;
use App\Services\Sales\PassTokenService;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->event = eventOnSale(seats: 10);
    $this->event->offers()->update(['bus_count' => 5]);
    $this->pass = paidOrder($this->event, 1)->passes->first()->fresh();
    app(MissionPlanner::class)->plan($this->event);

    $this->mission = Mission::query()->where('direction', Direction::Outbound)->sole();
    $this->conveyor = Staff::factory()->role(StaffRole::Conveyor)->create(['company_id' => $this->event->company_id]);
    $this->mission->update(['conveyor_id' => $this->conveyor->id]);
    $this->tokens = app(PassTokenService::class);
});

function scanQr(string $input): TestResponse
{
    Sanctum::actingAs(test()->conveyor, ['conveyor']);

    return test()->postJson('/api/v1/scans', ['mission_id' => test()->mission->id, 'input' => $input, 'client_uuid' => (string) Str::uuid()]);
}

it('accepte le QR tournant du moment et une période de décalage d\'horloge', function () {
    expect($this->pass->qr_secret)->toMatch('/^[0-9a-f]{40}$/');

    scanQr($this->tokens->rotating($this->pass, now()->subSeconds(30)->getTimestamp()))
        ->assertOk()->assertJsonPath('data.result', 'vert');
});

it('refuse une capture d\'écran du QR tournant, un code faux et le QR fixe de l\'app', function () {
    scanQr($this->tokens->rotating($this->pass, now()->subMinutes(2)->getTimestamp()))
        ->assertJsonPath('data.result', 'rouge')->assertJsonPath('data.reason', 'qr_expire');

    scanQr($this->tokens->sign($this->pass).'.'.now()->getTimestamp().'.12345678')
        ->assertJsonPath('data.reason', 'qr_expire');

    scanQr($this->tokens->sign($this->pass))
        ->assertJsonPath('data.result', 'rouge')->assertJsonPath('data.reason', 'qr_expire');
});

it('accepte le QR fixe d\'Apple Wallet en orange, pièce à vérifier', function () {
    scanQr($this->tokens->sign($this->pass, wallet: true))
        ->assertJsonPath('data.result', 'orange')->assertJsonPath('data.reason', 'qr_fixe');
});

it('accepte encore le QR fixe quand le QR tournant n\'est pas exigé (transition)', function () {
    config(['eventtrans.qr.rotation_required' => false]);

    scanQr($this->tokens->sign($this->pass))->assertJsonPath('data.result', 'vert');
});

it('change le secret quand le Pass est offert : l\'ancien QR tournant ne passe plus', function () {
    $old = $this->tokens->rotating($this->pass);
    $secret = $this->pass->qr_secret;
    app(TransferPass::class)->handle($this->pass, $this->pass->holder, '0505050505');

    expect($this->pass->fresh()->qr_secret)->not->toBe($secret);
    scanQr($old)->assertJsonPath('data.result', 'rouge')->assertJsonPath('data.reason', 'qr_perime');
    scanQr($this->tokens->rotating($this->pass->fresh()))->assertJsonPath('data.result', 'vert');
});

it('donne à l\'app spectateur de quoi calculer le QR tournant, et au convoyeur de quoi le vérifier hors ligne', function () {
    Sanctum::actingAs($this->pass->holder, ['customer']);

    $qr = $this->getJson("/api/v1/passes/{$this->pass->code}")->assertOk()->json('data.qr');

    expect($qr)->toMatchArray(['format' => '{token}.{timestamp}.{totp}', 'algorithm' => 'SHA1', 'digits' => 8, 'period' => 30, 'totp_secret_hex' => $this->pass->qr_secret])
        ->and($qr['token'])->toBe($this->tokens->sign($this->pass));

    // Recalcul « côté app » avec les seules données de l'API, accepté au scan.
    $now = now()->getTimestamp();
    scanQr($qr['token'].'.'.$now.'.'.PassTokenService::totp($qr['totp_secret_hex'], intdiv($now, $qr['period'])))
        ->assertJsonPath('data.result', 'vert');

    $this->travelTo($this->mission->planned_departure_at->copy()->subHour());
    Sanctum::actingAs($this->conveyor, ['conveyor']);
    $this->getJson("/api/v1/missions/{$this->mission->id}/manifest")
        ->assertOk()
        ->assertJsonPath('data.qr.period', 30)
        ->assertJsonPath('data.qr.tolerance_periods', 1)
        ->assertJsonPath('data.passes.0.qr_secret_hex', $this->pass->qr_secret);
});

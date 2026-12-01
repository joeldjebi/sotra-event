<?php

use App\Enums\PassStatus;
use App\Livewire\Site\PassShow;
use App\Models\Pass;
use App\Services\Sales\PassTokenService;
use App\Services\Sales\WalletPassService;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/**
 * Certificats jetables (autorité « WWDR » et certificat du pass) et compte de service Google, dans un dossier de test.
 */
beforeEach(function () {
    $dir = 'storage/framework/testing/wallet';
    File::ensureDirectoryExists(base_path($dir));

    $caKey = openssl_pkey_new(['private_key_bits' => 2048]);
    $caCert = openssl_csr_sign(openssl_csr_new(['commonName' => 'Test WWDR'], $caKey), null, $caKey, 1);
    $passKey = openssl_pkey_new(['private_key_bits' => 2048]);
    $passCert = openssl_csr_sign(openssl_csr_new(['commonName' => 'Pass Type ID: pass.test'], $passKey), $caCert, $caKey, 1);

    openssl_x509_export($caCert, $caPem);
    openssl_x509_export($passCert, $passPem);
    openssl_pkey_export($passKey, $passKeyPem);
    File::put(base_path("$dir/wwdr.pem"), $caPem);
    File::put(base_path("$dir/passcertificate.pem"), $passPem);
    File::put(base_path("$dir/passkey.pem"), $passKeyPem);

    $googleKey = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($googleKey, $googlePem);
    File::put(base_path("$dir/google.json"), json_encode(['client_email' => 'wallet@test.iam.gserviceaccount.com', 'private_key' => $googlePem]));
    $this->googlePublicKey = openssl_pkey_get_details($googleKey)['key'];

    config([
        'services.apple_wallet.pass_type_identifier' => 'pass.com.bwan.mysignal.privilegecard',
        'services.apple_wallet.team_identifier' => 'PXVBM79B5Q',
        'services.apple_wallet.certificate_path' => "$dir/passcertificate.pem",
        'services.apple_wallet.key_path' => "$dir/passkey.pem",
        'services.apple_wallet.wwdr_path' => "$dir/wwdr.pem",
        'services.apple_wallet.asset_path' => 'resources/wallet/apple',
        'services.google_wallet.issuer_id' => '3388000000023162364',
        'services.google_wallet.class_id' => '3388000000023162364.privilegecard',
        'services.google_wallet.service_account_path' => "$dir/google.json",
    ]);

    $this->event = eventOnSale();
    $this->pass = paidOrder($this->event, 1)->passes->first()->fresh();
});

afterEach(fn () => File::deleteDirectory(base_path('storage/framework/testing/wallet')));

it('génère un pass Apple Wallet signé, avec le même QR que l\'application', function () {
    $links = app(WalletPassService::class)->links($this->pass);

    $response = $this->get($links['apple_url'])
        ->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.apple.pkpass');

    $file = tempnam(sys_get_temp_dir(), 'pkpass');
    file_put_contents($file, $response->getContent());
    $zip = new ZipArchive;
    $zip->open($file);

    $passJson = json_decode($zip->getFromName('pass.json'), true);
    $manifest = json_decode($zip->getFromName('manifest.json'), true);

    expect($passJson['passTypeIdentifier'])->toBe('pass.com.bwan.mysignal.privilegecard')
        ->and($passJson['teamIdentifier'])->toBe('PXVBM79B5Q')
        ->and($passJson['eventTicket']['primaryFields'][0]['value'])->toBe($this->event->name)
        // Apple Wallet : QR fixe marqué « wallet » (accepté en orange au scan).
        ->and($passJson['barcodes'][0]['message'])->toBe(app(PassTokenService::class)->sign($this->pass, wallet: true))
        ->and($manifest['pass.json'])->toBe(sha1($zip->getFromName('pass.json')))
        ->and($zip->getFromName('signature'))->not->toBeEmpty()
        ->and($zip->getFromName('icon.png'))->not->toBeFalse();

    $zip->close();
    unlink($file);
});

it('refuse un lien Apple Wallet modifié ou périmé après un transfert', function () {
    $url = app(WalletPassService::class)->links($this->pass)['apple_url'];

    $this->get($url.'x')->assertForbidden();

    $this->pass->increment('token_version');
    $this->get($url)->assertStatus(410);
});

it('génère un lien Google Wallet signé par le compte de service', function () {
    $url = app(WalletPassService::class)->links($this->pass)['google_url'];

    expect($url)->toStartWith('https://pay.google.com/gp/v/save/');

    [$header, $claims, $signature] = explode('.', substr($url, strlen('https://pay.google.com/gp/v/save/')));
    $decode = fn (string $part) => base64_decode(strtr($part, '-_', '+/'));
    $payload = json_decode($decode($claims), true);
    $object = $payload['payload']['genericObjects'][0];

    expect(openssl_verify("$header.$claims", $decode($signature), $this->googlePublicKey, OPENSSL_ALGO_SHA256))->toBe(1)
        ->and($payload['typ'])->toBe('savetowallet')
        ->and($object['classId'])->toBe('3388000000023162364.privilegecard')
        ->and($object['id'])->toStartWith('3388000000023162364.accestrans_')
        ->and($object['barcode']['value'])->toBe(app(PassTokenService::class)->sign($this->pass, wallet: true))
        // Google Wallet : QR tournant (TOTP du secret du Pass).
        ->and($object['rotatingBarcode']['valuePattern'])->toBe(app(PassTokenService::class)->sign($this->pass).'.{totp_timestamp_seconds}.{totp_value_0}')
        ->and($object['rotatingBarcode']['totpDetails']['parameters'][0]['key'])->toBe($this->pass->fresh()->qr_secret)
        ->and($object['rotatingBarcode']['totpDetails']['periodMillis'])->toBe('30000');
});

it('renvoie les liens wallet dans l\'API, et aucun pour un Pass annulé', function () {
    Sanctum::actingAs($this->pass->holder, ['customer']);

    $this->getJson('/api/v1/me/passes')
        ->assertOk()
        ->assertJsonPath('data.0.wallet.apple_url', fn ($url) => str_contains((string) $url, '/wallet/apple/'.$this->pass->code.'.pkpass'))
        ->assertJsonPath('data.0.wallet.google_url', fn ($url) => str_starts_with((string) $url, 'https://pay.google.com/'));

    $this->pass->update(['status' => PassStatus::Cancelled]);

    expect(app(WalletPassService::class)->links($this->pass->fresh()))->toBe(['apple_url' => null, 'google_url' => null]);
});

it('ne propose pas le wallet quand il n\'est pas configuré', function () {
    config(['services.apple_wallet.certificate_path' => null, 'services.google_wallet.issuer_id' => null]);

    expect(app(WalletPassService::class)->links($this->pass))->toBe(['apple_url' => null, 'google_url' => null]);
});

it('affiche les boutons d\'ajout au wallet sur le Pass du site', function () {
    $this->actingAs($this->pass->holder, 'customer');

    Livewire::test(PassShow::class, ['pass' => $this->pass])
        ->assertSee('Ajouter à Apple Wallet')
        ->assertSee('Ajouter à Google Wallet');
});

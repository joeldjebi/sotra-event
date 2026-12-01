<?php

namespace App\Services\Sales;

use App\Enums\PassStatus;
use App\Models\Pass;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Pass dans Apple Wallet et Google Wallet, sur le modèle de dashboard_structure (même configuration).
 *
 * Le QR code du pass porte le même jeton signé que le QR de l'application (PassTokenService) : le convoyeur le
 * scanne de la même façon, même hors ligne. Après un transfert, le jeton change : l'ancien pass du wallet n'est
 * plus accepté et le nouveau détenteur ajoute le sien.
 */
class WalletPassService
{
    public function __construct(private readonly PassTokenService $tokens) {}

    /**
     * Liens d'ajout au wallet ; null quand le pass n'a pas de QR valide ou que le wallet n'est pas configuré.
     *
     * @return array{apple_url: string|null, google_url: string|null}
     */
    public function links(Pass $pass): array
    {
        if (! $this->hasQr($pass)) {
            return ['apple_url' => null, 'google_url' => null];
        }

        return [
            'apple_url' => $this->appleConfigured()
                ? URL::signedRoute('wallet.apple', ['pass' => $pass->code, 'v' => $pass->token_version])
                : null,
            'google_url' => $this->googleSaveUrl($pass),
        ];
    }

    public function hasQr(Pass $pass): bool
    {
        return $pass->code !== null && in_array($pass->status, [PassStatus::Valid, PassStatus::OutboundUsed, PassStatus::ReturnUsed], true);
    }

    /**
     * Fichier .pkpass signé (contenu binaire).
     */
    public function applePass(Pass $pass): string
    {
        if (! $this->appleConfigured() || ! $this->hasQr($pass)) {
            throw new RuntimeException('Apple Wallet indisponible pour ce Pass.');
        }

        $workDir = storage_path('app/temp/wallet/'.Str::random(16));
        File::ensureDirectoryExists($workDir);

        try {
            $files = ['pass.json' => (string) json_encode($this->applePayload($pass), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];

            foreach (['icon.png', 'icon@2x.png', 'logo.png', 'logo@2x.png'] as $asset) {
                $path = base_path((string) config('services.apple_wallet.asset_path')).DIRECTORY_SEPARATOR.$asset;

                if (is_file($path)) {
                    $files[$asset] = (string) file_get_contents($path);
                }
            }

            $files['manifest.json'] = (string) json_encode(array_map('sha1', $files), JSON_UNESCAPED_SLASHES);
            file_put_contents($workDir.'/manifest.json', $files['manifest.json']);
            $files['signature'] = $this->sign($workDir.'/manifest.json', $workDir);

            $zipPath = $workDir.'/pass.pkpass';
            $zip = new ZipArchive;

            if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
                throw new RuntimeException('Impossible de créer le fichier .pkpass.');
            }

            foreach ($files as $name => $content) {
                $zip->addFromString($name, $content);
            }

            $zip->close();

            return (string) file_get_contents($zipPath);
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    /**
     * Lien « Enregistrer dans Google Wallet » (JWT RS256 signé par le compte de service).
     */
    public function googleSaveUrl(Pass $pass): ?string
    {
        $config = (array) config('services.google_wallet');

        if (! $this->hasQr($pass) || empty($config['issuer_id']) || empty($config['class_id']) || empty($config['service_account_path'])) {
            return null;
        }

        try {
            $path = base_path((string) $config['service_account_path']);
            $account = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

            if (! is_array($account) || empty($account['client_email']) || empty($account['private_key'])) {
                return null;
            }

            $claims = [
                'iss' => $account['client_email'],
                'aud' => 'google',
                'typ' => 'savetowallet',
                'iat' => time(),
                'origins' => [rtrim((string) config('app.url'), '/')],
                'payload' => ['genericObjects' => [$this->googleObject($pass, $config)]],
            ];

            return 'https://pay.google.com/gp/v/save/'.$this->jwt($claims, (string) $account['private_key']);
        } catch (\Throwable $exception) {
            Log::warning('Lien Google Wallet impossible', ['pass' => $pass->code, 'error' => $exception->getMessage()]);

            return null;
        }
    }

    private function appleConfigured(): bool
    {
        $config = (array) config('services.apple_wallet');

        if (empty($config['pass_type_identifier']) || empty($config['team_identifier'])) {
            return false;
        }

        foreach (['certificate_path', 'key_path', 'wwdr_path'] as $key) {
            if (empty($config[$key]) || ! is_file(base_path((string) $config[$key]))) {
                return false;
            }
        }

        return class_exists(ZipArchive::class) && function_exists('openssl_pkcs7_sign');
    }

    /**
     * @return array<string, mixed>
     */
    private function applePayload(Pass $pass): array
    {
        $pass->loadMissing(['event.venue', 'boardingPoint', 'holder']);
        $config = (array) config('services.apple_wallet');
        $point = $pass->boardingPoint;
        // Apple Wallet n'affiche qu'un QR fixe : marqué « wallet », accepté en orange (pièce à vérifier).
        $token = $this->tokens->sign($pass, wallet: true);

        return [
            'formatVersion' => 1,
            'passTypeIdentifier' => $config['pass_type_identifier'],
            'serialNumber' => $pass->code.'-v'.$pass->token_version,
            'teamIdentifier' => $config['team_identifier'],
            'organizationName' => $config['organization_name'],
            'description' => $config['description'],
            'logoText' => $config['logo_text'],
            'foregroundColor' => $config['foreground_color'],
            'backgroundColor' => $config['background_color'],
            'labelColor' => $config['label_color'],
            'relevantDate' => ($pass->includesOutbound() ? $point->departure_at : $point->return_departure_at)->toIso8601String(),
            'expirationDate' => $pass->event->ends_at->copy()->addDay()->toIso8601String(),
            'locations' => [[
                'latitude' => $point->location->getLatitude(),
                'longitude' => $point->location->getLongitude(),
                'relevantText' => "Point d'embarquement : {$point->place}",
            ]],
            'eventTicket' => [
                'primaryFields' => [['key' => 'event', 'label' => 'ÉVÉNEMENT', 'value' => $pass->event->name]],
                'secondaryFields' => [
                    ['key' => 'holder', 'label' => 'PASSAGER', 'value' => $this->holderName($pass)],
                    ['key' => 'pass', 'label' => 'PASS', 'value' => "{$pass->offer->label()} · {$pass->pass_type->label()}"],
                ],
                'auxiliaryFields' => array_values(array_filter([
                    ['key' => 'point', 'label' => 'EMBARQUEMENT', 'value' => "{$point->commune} · {$point->place}"],
                    $pass->includesOutbound() ? ['key' => 'outbound', 'label' => 'DÉPART ALLER', 'value' => $point->departure_at->translatedFormat('d/m H\hi')] : null,
                    $pass->includesReturn() ? ['key' => 'return', 'label' => 'DÉPART RETOUR', 'value' => $point->return_departure_at->translatedFormat('d/m H\hi')] : null,
                ])),
                'backFields' => [
                    ['key' => 'code', 'label' => 'Code du Pass', 'value' => (string) $pass->code],
                    ['key' => 'venue', 'label' => 'Lieu', 'value' => $pass->event->venue->name],
                    ['key' => 'date', 'label' => 'Date', 'value' => $pass->event->starts_at->translatedFormat('l j F Y, H\hi')],
                    ['key' => 'call', 'label' => 'Convocation', 'value' => 'Présentez-vous au point d\'embarquement '.$point->boardingCallAt()->format('H\hi').' au plus tard.'],
                ],
            ],
            'barcodes' => [['format' => 'PKBarcodeFormatQR', 'message' => $token, 'messageEncoding' => 'iso-8859-1', 'altText' => (string) $pass->code]],
            'barcode' => ['format' => 'PKBarcodeFormatQR', 'message' => $token, 'messageEncoding' => 'iso-8859-1', 'altText' => (string) $pass->code],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function googleObject(Pass $pass, array $config): array
    {
        $pass->loadMissing(['event.venue', 'boardingPoint', 'holder']);
        $point = $pass->boardingPoint;
        $text = fn (string $value): array => ['defaultValue' => ['language' => 'fr-FR', 'value' => $value]];

        $object = [
            'id' => $config['issuer_id'].'.accestrans_'.preg_replace('/[^A-Za-z0-9_]/', '_', (string) $pass->code).'_v'.$pass->token_version,
            'classId' => $config['class_id'],
            'state' => 'ACTIVE',
            'hexBackgroundColor' => $config['background_color'] ?: '#C9A227',
            'cardTitle' => $text($pass->event->name),
            'subheader' => $text("Pass {$pass->offer->label()} · {$pass->pass_type->label()}"),
            'header' => $text($this->holderName($pass)),
            // QR tournant recalculé par Google Wallet (TOTP du secret du Pass) ; QR fixe « wallet » en secours.
            'rotatingBarcode' => [
                'type' => 'QR_CODE',
                'valuePattern' => $this->tokens->sign($pass).'.{totp_timestamp_seconds}.{totp_value_0}',
                'alternateText' => (string) $pass->code,
                'totpDetails' => [
                    'periodMillis' => (string) (PassTokenService::period() * 1000),
                    'algorithm' => 'TOTP_SHA1',
                    'parameters' => [['key' => (string) $pass->qr_secret, 'valueLength' => (int) config('eventtrans.qr.digits')]],
                ],
            ],
            'barcode' => ['type' => 'QR_CODE', 'value' => $this->tokens->sign($pass, wallet: true), 'alternateText' => (string) $pass->code],
            'textModulesData' => array_values(array_filter([
                ['id' => 'date', 'header' => 'Date', 'body' => $pass->event->starts_at->translatedFormat('l j F Y, H\hi')],
                ['id' => 'point', 'header' => 'Embarquement', 'body' => "{$point->commune} · {$point->place}"],
                $pass->includesOutbound() ? ['id' => 'outbound', 'header' => 'Départ aller', 'body' => $point->departure_at->translatedFormat('d/m H\hi').' (convocation '.$point->boardingCallAt()->format('H\hi').')'] : null,
                $pass->includesReturn() ? ['id' => 'return', 'header' => 'Départ retour', 'body' => $point->return_departure_at->translatedFormat('d/m H\hi')] : null,
                ['id' => 'venue', 'header' => 'Lieu', 'body' => $pass->event->venue->name],
            ])),
        ];

        if (! empty($config['logo_url'])) {
            $object['logo'] = ['sourceUri' => ['uri' => $config['logo_url']], 'contentDescription' => $text('Logo')];
        }

        if (! empty($config['watermark_url'])) {
            $object['heroImage'] = ['sourceUri' => ['uri' => $config['watermark_url']], 'contentDescription' => $text((string) config('app.name'))];
        }

        return $object;
    }

    /**
     * Signature PKCS#7 détachée du manifeste (DER), avec le certificat du pass et le certificat intermédiaire WWDR.
     */
    private function sign(string $manifestPath, string $workDir): string
    {
        $config = (array) config('services.apple_wallet');
        $out = $workDir.'/signature.smime';
        $signed = openssl_pkcs7_sign(
            $manifestPath,
            $out,
            (string) file_get_contents(base_path((string) $config['certificate_path'])),
            [(string) file_get_contents(base_path((string) $config['key_path'])), (string) ($config['key_password'] ?? '')],
            [],
            PKCS7_BINARY | PKCS7_DETACHED,
            base_path((string) $config['wwdr_path']),
        );

        if (! $signed) {
            Log::error('Signature Apple Wallet impossible', ['error' => openssl_error_string()]);

            throw new RuntimeException('Signature Apple Wallet impossible : vérifiez les certificats et la clé.');
        }

        // Sortie S/MIME : on garde la partie « smime.p7s », encodée en base64, et on la décode en DER.
        $smime = (string) file_get_contents($out);
        $start = strpos($smime, 'filename="smime.p7s"');
        $body = $start === false ? '' : substr($smime, $start + strlen('filename="smime.p7s"'));
        $end = strpos($body, "\n------");
        $der = base64_decode(trim($end === false ? $body : substr($body, 0, $end)), true);

        if ($der === false || $der === '') {
            throw new RuntimeException('Signature Apple Wallet illisible.');
        }

        return $der;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function jwt(array $claims, string $privateKey): string
    {
        $segments = [
            $this->base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            $this->base64Url((string) json_encode($claims, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        ];

        if (! openssl_sign(implode('.', $segments), $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Signature du lien Google Wallet impossible.');
        }

        $segments[] = $this->base64Url($signature);

        return implode('.', $segments);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function holderName(Pass $pass): string
    {
        $name = $pass->holder->fullName();

        return $name !== '' ? $name : $pass->holder->phone;
    }
}

<?php

namespace App\Http\Controllers\Web\Site;

use App\Http\Controllers\Controller;
use App\Models\Pass;
use App\Services\Sales\WalletPassService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Téléchargement du Pass pour Apple Wallet (.pkpass), depuis le lien signé renvoyé par l'API (`wallet.apple_url`)
 * ou le bouton du site. Le lien porte la version du Pass : après un transfert, il ne fonctionne plus.
 */
class AppleWalletPassController extends Controller
{
    public function __invoke(Request $request, Pass $pass, WalletPassService $wallet): Response
    {
        abort_unless($request->integer('v') === $pass->token_version, 410, 'Ce lien n\'est plus valable : le Pass a été offert à quelqu\'un d\'autre.');
        abort_unless($wallet->hasQr($pass), 404, 'Ce Pass ne peut plus être ajouté au wallet.');

        try {
            $content = $wallet->applePass($pass);
        } catch (\Throwable $exception) {
            Log::error('Pass Apple Wallet impossible', ['pass' => $pass->code, 'error' => $exception->getMessage()]);
            abort(503, 'Apple Wallet est momentanément indisponible. Utilisez le QR code de l\'application.');
        }

        return response($content, 200, [
            'Content-Type' => 'application/vnd.apple.pkpass',
            'Content-Disposition' => 'attachment; filename="Pass-'.$pass->code.'.pkpass"',
            'Cache-Control' => 'no-store',
        ]);
    }
}

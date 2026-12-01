<?php

namespace App\Actions\Passes;

use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Pass;

/**
 * « Où montez-vous ? » : le spectateur indique l'arrêt de son trajet où il montera (ou le point d'embarquement,
 * avec null). Même prix, même QR : le choix sert aux alertes (« bus bientôt à votre arrêt ») et au convoyeur, qui
 * voit combien de passagers l'attendent à chaque arrêt. Le détenteur ou la personne avec qui il partage le Pass
 * peut choisir, tant que le bus aller n'est pas parti et que l'aller n'est pas scanné.
 */
class ChooseBoardingStop
{
    public function handle(Pass $pass, Customer $customer, ?int $stopId): Pass
    {
        if (! in_array($customer->id, [$pass->holder_id, $pass->shared_with_id], true)) {
            throw new ApiException('Seul le détenteur du Pass peut choisir son arrêt.', 'PASS_NOT_OWNED', 403);
        }

        if (! $pass->canChooseStop()) {
            throw new ApiException('L\'arrêt ne peut plus être modifié : le bus aller est parti ou le Pass a été utilisé.', 'STOP_NOT_EDITABLE', 409);
        }

        if ($stopId !== null && ! $pass->boardingPoint->stops()->whereKey($stopId)->exists()) {
            throw new ApiException('Cet arrêt ne fait pas partie du trajet de votre Pass.', 'STOP_NOT_FOUND', 422);
        }

        $before = ['boarding_stop_id' => $pass->boarding_stop_id];
        $pass->update(['boarding_stop_id' => $stopId]);
        AuditLog::record('pass_stop_chosen', $pass, $before, ['boarding_stop_id' => $stopId]);

        return $pass;
    }
}

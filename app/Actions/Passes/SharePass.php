<?php

namespace App\Actions\Passes;

use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Pass;
use App\Services\Sales\PassNotifier;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;

/**
 * « Partager ce Pass » : le détenteur le garde, et la personne choisie (par son numéro) le voit aussi dans ses
 * Pass, avec le même QR. Une seule personne à la fois ; partager avec un autre numéro remplace le partage.
 * Sans compte, le destinataire reçoit un compte en attente : il retrouve le Pass en se connectant avec ce numéro.
 * Il est prévenu par SMS et WhatsApp, avec le lien de son Pass et l'invitation à installer l'application.
 */
class SharePass
{
    public function __construct(private readonly PassNotifier $notifier) {}

    public function share(Pass $pass, Customer $owner, string $phone): Pass
    {
        if ($pass->holder_id !== $owner->id) {
            throw new ApiException('Seul le détenteur peut partager ce Pass.', 'PASS_NOT_OWNED', 403);
        }

        if (! $pass->isShareable()) {
            throw new ApiException('Ce Pass ne peut plus être partagé.', 'PASS_NOT_SHAREABLE');
        }

        $to = PhoneNumber::parse($phone);

        if ($to->e164 === $owner->phone) {
            throw new ApiException('Ce Pass est déjà le vôtre : indiquez le numéro d\'une autre personne.', 'PASS_SAME_HOLDER');
        }

        $pass = DB::transaction(function () use ($pass, $to): Pass {
            $pass = Pass::query()->lockForUpdate()->findOrFail($pass->id);
            $recipient = Customer::query()->firstOrCreate(['phone' => $to->e164]);
            $before = ['shared_with_id' => $pass->shared_with_id];

            $pass->update(['shared_with_id' => $recipient->id, 'shared_at' => now()]);
            AuditLog::record('pass_shared', $pass, $before, ['shared_with_id' => $recipient->id]);

            return $pass;
        });

        $this->notifier->passShared($pass->fresh(['holder', 'sharedWith', 'event', 'boardingPoint']), $owner);

        return $pass;
    }

    public function stop(Pass $pass, Customer $owner): Pass
    {
        if ($pass->holder_id !== $owner->id) {
            throw new ApiException('Seul le détenteur peut arrêter le partage.', 'PASS_NOT_OWNED', 403);
        }

        if ($pass->shared_with_id === null) {
            return $pass;
        }

        AuditLog::record('pass_unshared', $pass, ['shared_with_id' => $pass->shared_with_id], ['shared_with_id' => null]);
        $pass->update(['shared_with_id' => null, 'shared_at' => null]);

        return $pass;
    }
}

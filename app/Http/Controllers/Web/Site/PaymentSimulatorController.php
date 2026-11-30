<?php

namespace App\Http\Controllers\Web\Site;

use App\Actions\Payments\HandlePaymentNotification;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Integrations\Payment\FakeAggregator;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Simulateur de l'agrégateur (pilote « fake » uniquement) : joue le rôle du téléphone du spectateur qui confirme
 * ou refuse le paiement, puis envoie le webhook signé comme le ferait l'agrégateur.
 *
 * Tant qu'aucun agrégateur réel n'est branché, il sert aussi aux tests en production, mais seulement pour un membre
 * de l'équipe ACCES TRANS connecté à la console (gestion des Pass) : un spectateur ne peut pas valider son propre
 * paiement. Il disparaît dès qu'un vrai pilote de paiement est configuré.
 */
class PaymentSimulatorController extends Controller
{
    public function show(string $reference): View
    {
        return view('site.payment-simulator', ['payment' => $this->payment($reference)]);
    }

    public function respond(Request $request, string $reference, FakeAggregator $aggregator, HandlePaymentNotification $handler): RedirectResponse
    {
        $payment = $this->payment($reference);
        $outcome = $request->input('outcome') === 'accept' ? PaymentStatus::Succeeded : PaymentStatus::Failed;

        $webhook = $aggregator->simulate($payment, $outcome, $outcome === PaymentStatus::Failed ? 'Refusé par le titulaire' : null);

        // Même chemin qu'un vrai webhook : signature vérifiée puis traitement idempotent.
        $notification = $aggregator->parseWebhook(Request::create('/', 'POST', server: ['HTTP_'.str_replace('-', '_', strtoupper(FakeAggregator::SIGNATURE_HEADER)) => $webhook['signature']], content: $webhook['body']));
        $handler->handle($aggregator->name(), $notification);

        return redirect()->route('payments.simulator', $reference)->with('flash', $outcome === PaymentStatus::Succeeded ? 'Paiement confirmé.' : 'Paiement refusé.');
    }

    private function payment(string $reference): Payment
    {
        abort_unless(config('eventtrans.drivers.payment') === 'fake', 404);
        $teamMember = auth()->guard(config('fortify.guard'))->user();

        abort_if(
            app()->isProduction() && ! ($teamMember instanceof User && $teamMember->can(Permission::PassesManage->value)),
            403,
            'Paiement simulé : en production, seule l\'équipe ACCES TRANS connectée à la console peut le confirmer.',
        );

        return Payment::query()->with('order.event')->where('provider_reference', $reference)->firstOrFail();
    }
}

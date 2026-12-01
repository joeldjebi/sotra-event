<?php

namespace App\Console\Commands;

use App\Actions\Payments\ApplyPaymentResult;
use App\Enums\PaymentStatus;
use App\Models\AuditLog;
use App\Models\Payment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Valide (ou refuse) à la main un paiement resté en attente, après vérification dans le tableau de bord de
 * l'agrégateur : utile tant que FineoPay n'offre pas de consultation de statut et quand son callback n'arrive pas.
 * Même traitement qu'une confirmation de l'agrégateur (Pass émis, ou remboursement si les places ne sont plus
 * disponibles), avec la référence de la transaction et une trace dans le journal d'audit.
 */
#[Signature('payments:confirm
    {reference : Référence du paiement (PAY-…)}
    {--operator-reference= : Référence de la transaction chez l\'agrégateur (TRX…), obligatoire pour valider}
    {--refuse : Marquer le paiement en échec au lieu de le valider}
    {--reason= : Motif du refus}
    {--force : Ne pas demander de confirmation}')]
#[Description('Valide ou refuse à la main un paiement en attente, après vérification chez l\'agrégateur')]
class ConfirmPayment extends Command
{
    public function handle(ApplyPaymentResult $apply): int
    {
        $payment = Payment::query()->with('order.event')->where('provider_reference', (string) $this->argument('reference'))->first();

        if ($payment === null) {
            $this->error('Paiement introuvable : vérifiez la référence PAY-….');

            return self::FAILURE;
        }

        if ($payment->status !== PaymentStatus::Pending) {
            $this->error("Ce paiement n'est plus en attente : {$payment->status->label()}. Rien n'a été modifié.");

            return self::FAILURE;
        }

        $refuse = (bool) $this->option('refuse');
        $operatorReference = trim((string) $this->option('operator-reference'));

        if (! $refuse && $operatorReference === '') {
            $this->error('Indiquez --operator-reference=TRX… : la référence de la transaction réussie chez l\'agrégateur.');

            return self::FAILURE;
        }

        $order = $payment->order;
        $this->table(['Paiement', 'Commande', 'Événement', 'Montant', 'Statut commande', 'Créé le'], [[
            $payment->provider_reference,
            $order->reference,
            $order->event->name,
            number_format($payment->amount, 0, ',', ' ').' FCFA',
            $order->status->label(),
            $payment->created_at->format('d/m/Y H:i'),
        ]]);

        $question = $refuse
            ? 'Marquer ce paiement en échec ?'
            : "Valider ce paiement de {$payment->amount} FCFA (transaction {$operatorReference}) et émettre les Pass ?";

        if (! $this->option('force') && ! $this->confirm($question)) {
            $this->warn('Annulé : rien n\'a été modifié.');

            return self::FAILURE;
        }

        if ($operatorReference !== '') {
            $payment->update(['operator_reference' => $operatorReference]);
        }

        $reason = $refuse ? (trim((string) $this->option('reason')) ?: 'Refusé manuellement par ACCES TRANS.') : null;
        $apply->handle($payment, $refuse ? PaymentStatus::Failed : PaymentStatus::Succeeded, $reason);

        $payment->refresh();
        $order->refresh();

        AuditLog::record($refuse ? 'payment_refused_manually' : 'payment_confirmed_manually', $payment,
            ['status' => PaymentStatus::Pending->value],
            ['status' => $payment->status->value, 'operator_reference' => $operatorReference ?: null, 'order_status' => $order->status->value, 'reason' => $reason],
        );

        $passes = $order->passes()->pluck('code')->filter()->all();
        $this->info("Paiement {$payment->status->label()} · commande {$order->reference} : {$order->status->label()}.");

        if ($passes !== []) {
            $this->line('Pass émis : '.implode(', ', $passes));
        }

        return self::SUCCESS;
    }
}

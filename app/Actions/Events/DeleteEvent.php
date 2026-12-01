<?php

namespace App\Actions\Events;

use App\Enums\PassStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Mission;
use App\Models\Order;
use App\Models\Pass;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Refund;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Suppression définitive d'un événement et de tout ce qui lui est lié (réservée au super administrateur) :
 * commandes, Pass, paiements, remboursements, reversements, missions (positions, scans, notifications,
 * affectations), pannes et interventions, points d'embarquement et arrêts, offres, grille, zones, avis,
 * réclamations, messages du promoteur, visuel. Les comptes des spectateurs sont conservés.
 *
 * Irréversible : le récapitulatif (ventes, montants) est gardé dans le journal d'audit.
 */
class DeleteEvent
{
    /**
     * Ce qui sera effacé, à montrer avant confirmation.
     *
     * @return array{orders: int, paid_passes: int, paid_amount: int, refunds: int, payouts: int, missions: int, scans: int, complaints: int, reviews: int, boarding_points: int}
     */
    public function summary(Event $event): array
    {
        $orderIds = Order::query()->withoutGlobalScopes()->where('event_id', $event->id)->pluck('id');
        $missionIds = Mission::query()->withoutGlobalScopes()->where('event_id', $event->id)->pluck('id');

        return [
            'orders' => $orderIds->count(),
            'paid_passes' => Pass::query()->withoutGlobalScopes()->where('event_id', $event->id)->whereIn('status', PassStatus::sold())->count(),
            'paid_amount' => (int) Payment::query()->whereIn('order_id', $orderIds)->where('status', PaymentStatus::Succeeded)->sum('amount'),
            'refunds' => Refund::query()->withoutGlobalScopes()->where('event_id', $event->id)->count(),
            'payouts' => Payout::query()->withoutGlobalScopes()->where('event_id', $event->id)->count(),
            'missions' => $missionIds->count(),
            'scans' => DB::table('scans')->whereIn('mission_id', $missionIds)->count(),
            'complaints' => DB::table('complaints')->where('event_id', $event->id)->count(),
            'reviews' => DB::table('reviews')->where('event_id', $event->id)->count(),
            'boarding_points' => DB::table('boarding_points')->where('event_id', $event->id)->count(),
        ];
    }

    public function handle(Event $event, User $admin): void
    {
        if (! $admin->hasRole(Role::SuperAdmin->value)) {
            throw new AuthorizationException('Seul le super administrateur peut supprimer un événement.');
        }

        $summary = $this->summary($event);
        $visual = $event->visual_path;

        DB::transaction(function () use ($event, $summary): void {
            $passIds = Pass::query()->withoutGlobalScopes()->where('event_id', $event->id)->pluck('id');

            // Ordre imposé par les clés étrangères « restrict » : remboursements et reversements d'abord, puis
            // commandes (Pass et paiements en cascade), missions (positions, scans, pannes…), enfin l'événement
            // (points, arrêts, offres, grille, zones, avis, réclamations… en cascade).
            Refund::query()->withoutGlobalScopes()->where(fn ($query) => $query->where('event_id', $event->id)->orWhereIn('pass_id', $passIds))->delete();
            Payout::query()->withoutGlobalScopes()->where('event_id', $event->id)->delete();
            Order::query()->withoutGlobalScopes()->where('event_id', $event->id)->delete();
            Pass::query()->withoutGlobalScopes()->where('event_id', $event->id)->delete();
            Mission::query()->withoutGlobalScopes()->where('event_id', $event->id)->delete();

            AuditLog::record('event_deleted', null, [
                'event_id' => $event->id,
                'name' => $event->name,
                'starts_at' => $event->starts_at->toIso8601String(),
                'company_id' => $event->company_id,
                'promoter_id' => $event->promoter_id,
                'status' => $event->status->value,
            ] + $summary);

            Event::query()->withoutGlobalScopes()->whereKey($event->id)->delete();
        });

        if ($visual !== null) {
            Storage::disk('public')->delete($visual);
        }
    }
}

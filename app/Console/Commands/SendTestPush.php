<?php

namespace App\Console\Commands;

use App\Contracts\PushSender;
use App\Models\Customer;
use App\Models\OutboundMessage;
use App\Models\Staff;
use App\Support\PhoneNumber;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Diagnostic des notifications push : envoie une notification de test aux téléphones enregistrés d'un spectateur
 * ou d'un membre du personnel (connecté au moins une fois à l'app, qui a appelé POST /me/devices).
 */
#[Signature('push:test {phone : Numéro du compte, ex. 0700000000} {--staff : Compte du personnel (app pro) plutôt que spectateur}')]
#[Description('Envoie une notification push de test aux téléphones enregistrés d\'un compte')]
class SendTestPush extends Command
{
    public function handle(PushSender $push): int
    {
        try {
            $phone = PhoneNumber::parse((string) $this->argument('phone'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        $owner = $this->option('staff')
            ? Staff::query()->withoutGlobalScopes()->where('phone', $phone->e164)->first()
            : Customer::query()->where('phone', $phone->e164)->first();

        if ($owner === null) {
            $this->error('Aucun compte '.($this->option('staff') ? 'du personnel' : 'spectateur').' pour ce numéro.');

            return self::FAILURE;
        }

        $devices = $owner->pushDevices()->get();
        $this->line('Pilote : '.config('eventtrans.drivers.push').' · téléphones enregistrés : '.$devices->count().' ('.$devices->pluck('platform')->join(', ').')');

        $title = 'ACCES TRANS';
        $body = 'Notification de test envoyée le '.now()->format('d/m/Y à H\hi').'.';
        $owner instanceof Staff ? $push->sendToStaff($owner, $title, $body, ['type' => 'test']) : $push->send($owner, $title, $body, ['type' => 'test']);

        $message = OutboundMessage::query()->where('channel', 'push')->latest('id')->first();
        $this->table(['Statut', 'Téléphones', 'Reçus par Firebase', 'Erreur'], [[
            $message->status ?? '—',
            $message?->meta['delivery']['devices'] ?? $devices->count(),
            $message?->meta['delivery']['delivered'] ?? '—',
            $message?->meta['delivery']['error'] ?? '—',
        ]]);

        return $message?->status === 'sent' || config('eventtrans.drivers.push') === 'log' ? self::SUCCESS : self::FAILURE;
    }
}

<?php

namespace App\Jobs;

use App\Enums\MissionStep;
use App\Models\Mission;
use App\Services\Operations\MissionStepNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Notifications d'une étape de mission aux passagers concernés, en tâche de fond (un bus = des dizaines de
 * passagers : l'application du convoyeur n'attend pas l'envoi des SMS).
 */
class SendMissionStepNotifications implements ShouldQueue
{
    use Queueable;

    /**
     * @param  int|null  $stopId  arrêt concerné (étape « bus bientôt à votre arrêt »)
     */
    public function __construct(public int $missionId, public MissionStep $step, public ?int $stopId = null) {}

    public function handle(MissionStepNotifier $notifier): void
    {
        $mission = Mission::query()->withoutGlobalScopes()->find($this->missionId);

        if ($mission !== null) {
            $notifier->notify($mission, $this->step, $this->stopId);
        }
    }
}

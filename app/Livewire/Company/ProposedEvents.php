<?php

namespace App\Livewire\Company;

use App\Enums\EventStatus;
use App\Enums\Permission;
use App\Livewire\Concerns\AuthorizesPermission;
use App\Models\Event;
use App\Models\User;
use App\Services\EventWorkflow;
use Illuminate\View\View;
use Livewire\Component;

/**
 * Espace compagnie · Direction commerciale · Événements proposés (CO-04) :
 * liste des événements de la compagnie ; le détail, l'acceptation et la négociation sont sur la page de l'événement
 * (EventDetail). L'acceptation reste possible directement depuis la liste.
 */
class ProposedEvents extends Component
{
    use AuthorizesPermission;

    protected function permission(): Permission
    {
        return Permission::ProposedEventsView;
    }

    protected function managePermission(): Permission
    {
        return Permission::ProposedEventsRespond;
    }

    public function accept(int $eventId, EventWorkflow $workflow): void
    {
        $this->authorizeManage();
        $event = $this->findEvent($eventId);
        $workflow->accept($event, $this->actor());
        $this->notify("{$event->name} accepté.");
    }

    /**
     * Le scope compagnie limite déjà aux événements de la compagnie ; un brouillon reste invisible.
     */
    private function findEvent(int $eventId): Event
    {
        return Event::query()->whereIn('status', EventStatus::visibleToCompany())->findOrFail($eventId);
    }

    private function actor(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    public function render(): View
    {
        $events = Event::query()
            ->with(['venue', 'promoter'])
            ->withCount('boardingPoints')
            ->whereIn('status', EventStatus::visibleToCompany())
            ->orderByRaw("case status when 'propose' then 0 when 'en_negociation' then 1 else 2 end")
            ->orderBy('starts_at')
            ->get();

        return view('livewire.company.proposed-events', [
            'pending' => $events->filter(fn (Event $event) => in_array($event->status, [EventStatus::Proposed, EventStatus::Negotiating], true)),
            'others' => $events->reject(fn (Event $event) => in_array($event->status, [EventStatus::Proposed, EventStatus::Negotiating], true)),
        ]);
    }
}

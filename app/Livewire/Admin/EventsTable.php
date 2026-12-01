<?php

namespace App\Livewire\Admin;

use App\Actions\Events\DeleteEvent;
use App\Enums\EventStatus;
use App\Enums\Permission;
use App\Enums\Role;
use App\Livewire\Concerns\ManagesRecords;
use App\Models\Event;
use App\Models\User;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Console ACCES EVENT · Événements : liste et accès à la configuration en 5 onglets (le 5e, bus et places, facultatif) (§ 7 CDC).
 * Le super administrateur peut supprimer définitivement un événement et tout ce qui lui est lié (nom à retaper).
 */
class EventsTable extends Component
{
    use ManagesRecords;

    #[Url(except: '')]
    public string $statusFilter = '';

    /** Suppression définitive (super administrateur) : événement visé, récapitulatif et nom à retaper. */
    public bool $showDelete = false;

    public ?int $deletingId = null;

    public string $confirmName = '';

    protected function permission(): Permission
    {
        return Permission::EventsView;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::EventsManage;
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function canDelete(): bool
    {
        return auth()->user()?->hasRole(Role::SuperAdmin->value) === true;
    }

    public function confirmDelete(int $eventId): void
    {
        abort_unless($this->canDelete(), 403);
        $this->deletingId = Event::query()->findOrFail($eventId)->id;
        $this->confirmName = '';
        $this->resetValidation();
        $this->showDelete = true;
    }

    /**
     * Supprime l'événement et tout ce qui lui est lié, après avoir retapé son nom.
     */
    public function delete(DeleteEvent $deleteEvent): void
    {
        abort_unless($this->canDelete(), 403);
        $this->resetValidation();
        $event = Event::query()->findOrFail($this->deletingId);

        if (trim($this->confirmName) !== $event->name) {
            $this->addError('confirmName', 'Retapez exactement le nom de l\'événement pour confirmer.');

            return;
        }

        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $deleteEvent->handle($event, $user);

        $this->reset(['showDelete', 'deletingId', 'confirmName']);
        $this->notify("« {$event->name} » et tout ce qui lui était lié ont été supprimés.");
    }

    public function render(DeleteEvent $deleteEvent): View
    {
        $deleting = $this->deletingId !== null ? Event::query()->find($this->deletingId) : null;

        return view('livewire.admin.events-table', [
            'events' => Event::query()
                ->with(['venue', 'company', 'promoter'])
                ->withCount('boardingPoints')
                ->when($this->statusFilter !== '', fn ($query) => $query->where('status', $this->statusFilter))
                ->when($this->search !== '', fn ($query) => $query->whereRaw('lower(name) like ?', [$this->searchTerm()]))
                ->orderByDesc('starts_at')
                ->paginate(15),
            'statuses' => EventStatus::options(),
            'deleting' => $deleting,
            'deletionSummary' => $deleting !== null ? $deleteEvent->summary($deleting) : null,
        ]);
    }
}

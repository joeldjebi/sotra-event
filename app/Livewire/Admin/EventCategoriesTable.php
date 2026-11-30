<?php

namespace App\Livewire\Admin;

use App\Enums\Permission;
use App\Livewire\Concerns\ManagesRecords;
use App\Models\EventCategory;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Component;

/**
 * Console ACCES EVENT · Catégories d'événements : chaque événement en a une ; les applications les listent
 * (`GET /categories`) et filtrent les événements par catégorie. Une catégorie utilisée se désactive au lieu
 * d'être supprimée.
 */
class EventCategoriesTable extends Component
{
    use ManagesRecords;

    public string $name = '';

    public string $position = '';

    public bool $is_active = true;

    protected function permission(): Permission
    {
        return Permission::EventsManage;
    }

    public function create(): void
    {
        $this->reset(['name', 'is_active', 'editingId']);
        $this->position = (string) ((int) EventCategory::query()->max('position') + 1);
        $this->resetValidation();
        $this->showForm = true;
    }

    public function edit(int $categoryId): void
    {
        $category = EventCategory::query()->findOrFail($categoryId);
        $this->resetValidation();
        $this->editingId = $category->id;
        $this->name = $category->name;
        $this->position = (string) $category->position;
        $this->is_active = $category->is_active;
        $this->showForm = true;
    }

    public function save(): void
    {
        $this->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('event_categories', 'name')->ignore($this->editingId)],
            'position' => ['required', 'integer', 'between:0,999'],
            'is_active' => ['boolean'],
        ], attributes: ['name' => 'nom', 'position' => 'ordre']);

        $slug = Str::slug($this->name);

        if (EventCategory::query()->where('slug', $slug)->whereKeyNot($this->editingId)->exists()) {
            $this->addError('name', 'Une catégorie porte déjà un nom très proche.');

            return;
        }

        $category = EventCategory::query()->updateOrCreate(['id' => $this->editingId], [
            'name' => trim($this->name),
            'slug' => $slug,
            'position' => (int) $this->position,
            'is_active' => $this->is_active,
        ]);

        $this->showForm = false;
        $this->notify($this->editingId ? "{$category->name} mise à jour." : "{$category->name} ajoutée.");
    }

    public function toggleActive(int $categoryId): void
    {
        $category = EventCategory::query()->findOrFail($categoryId);
        $category->update(['is_active' => ! $category->is_active]);
        $this->notify($category->is_active ? "{$category->name} réactivée." : "{$category->name} désactivée : elle n'est plus proposée pour un nouvel événement.");
    }

    public function delete(int $categoryId): void
    {
        $category = EventCategory::query()->withCount('events')->findOrFail($categoryId);

        if ($category->events_count > 0) {
            $this->notify("{$category->name} est utilisée par {$category->events_count} événement(s) : désactivez-la plutôt.", 'danger');

            return;
        }

        $category->delete();
        $this->notify("{$category->name} supprimée.");
    }

    public function render(): View
    {
        return view('livewire.admin.event-categories-table', [
            'categories' => EventCategory::query()
                ->withCount('events')
                ->when($this->search !== '', fn ($query) => $query->whereRaw('lower(name) like ?', [$this->searchTerm()]))
                ->orderBy('position')
                ->orderBy('name')
                ->paginate(20),
        ]);
    }
}

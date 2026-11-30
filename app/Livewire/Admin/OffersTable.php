<?php

namespace App\Livewire\Admin;

use App\Enums\Permission;
use App\Livewire\Concerns\ManagesRecords;
use App\Models\EventOffer;
use App\Models\OfferSetting;
use Illuminate\View\View;
use Livewire\Component;

/**
 * Console ACCES EVENT · Offres : nom affiché, description, ordre et activation des trois offres (Standard,
 * Premium, Gold). Les codes restent fixes ; on ne crée ni ne supprime d'offre. Une offre désactivée n'est plus
 * proposée pour un nouvel événement ; les événements qui l'ont déjà la gardent.
 */
class OffersTable extends Component
{
    use ManagesRecords;

    public string $name = '';

    public string $description = '';

    public string $position = '';

    public bool $is_active = true;

    protected function permission(): Permission
    {
        return Permission::EventsManage;
    }

    public function edit(int $settingId): void
    {
        $setting = OfferSetting::query()->findOrFail($settingId);
        $this->resetValidation();
        $this->editingId = $setting->id;
        $this->name = $setting->name;
        $this->description = $setting->description;
        $this->position = (string) $setting->position;
        $this->is_active = $setting->is_active;
        $this->showForm = true;
    }

    public function save(): void
    {
        $setting = OfferSetting::query()->findOrFail($this->editingId);

        $this->validate([
            'name' => ['required', 'string', 'max:40'],
            'description' => ['required', 'string', 'max:160'],
            'position' => ['required', 'integer', 'between:0,99'],
            'is_active' => ['boolean'],
        ], attributes: ['name' => 'nom', 'position' => 'ordre']);

        if (! $this->is_active && ! OfferSetting::query()->whereKeyNot($setting->id)->where('is_active', true)->exists()) {
            $this->addError('is_active', 'Gardez au moins une offre active.');

            return;
        }

        $setting->update([
            'name' => trim($this->name),
            'description' => trim($this->description),
            'position' => (int) $this->position,
            'is_active' => $this->is_active,
        ]);

        $this->showForm = false;
        $this->notify("Offre {$setting->name} mise à jour.");
    }

    public function render(): View
    {
        $settings = OfferSetting::query()->orderBy('position')->orderBy('id')->get();
        $eventCounts = EventOffer::query()->selectRaw('offer, count(*) as total')->groupBy('offer')->pluck('total', 'offer');

        return view('livewire.admin.offers-table', [
            'settings' => $settings,
            'eventCounts' => $eventCounts,
        ]);
    }
}

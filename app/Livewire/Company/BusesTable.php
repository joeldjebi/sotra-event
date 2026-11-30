<?php

namespace App\Livewire\Company;

use App\Enums\BusCategory;
use App\Enums\BusFeature;
use App\Enums\BusStatus;
use App\Enums\BusType;
use App\Enums\Offer;
use App\Enums\Permission;
use App\Imports\BusesImport;
use App\Livewire\Concerns\HandlesImport;
use App\Livewire\Concerns\ManagesRecords;
use App\Models\Bus;
use App\Models\Depot;
use App\Models\Scopes\CompanyScope;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Espace compagnie · Exploitation · Bus (flotte) : numéro, immatriculation, places, gamme (offre assurée), type de
 * véhicule, équipements, marque, modèle, année, statut et dépôt.
 */
class BusesTable extends Component
{
    use HandlesImport, ManagesRecords;

    #[Url(except: '')]
    public string $statusFilter = '';

    public string $number = '';

    public string $plate = '';

    public string $capacity = '50';

    public string $category = 'standard';

    public string $type = 'standard';

    /** @var list<string> codes BusFeature */
    public array $features = [];

    public string $brand = '';

    public string $model = '';

    public string $year = '';

    public string $status = 'en_service';

    public ?int $depot_id = null;

    public string $notes = '';

    protected function permission(): Permission
    {
        return Permission::FleetView;
    }

    protected function managePermission(): Permission
    {
        return Permission::FleetManage;
    }

    protected function importClass(): string
    {
        return BusesImport::class;
    }

    protected function importAuditAction(): string
    {
        return 'buses_imported';
    }

    protected function templateFileName(): string
    {
        return 'modele-import-bus.xlsx';
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function create(): void
    {
        $this->authorizeManage();
        $this->reset(['number', 'plate', 'capacity', 'category', 'type', 'features', 'brand', 'model', 'year', 'status', 'depot_id', 'notes', 'editingId']);
        $this->resetValidation();
        $this->showForm = true;
    }

    public function edit(int $busId): void
    {
        $this->authorizeManage();
        $bus = Bus::query()->findOrFail($busId);
        $this->resetValidation();
        $this->editingId = $bus->id;
        $this->number = $bus->number;
        $this->plate = $bus->plate;
        $this->capacity = (string) $bus->capacity;
        $this->category = $bus->category->value;
        $this->type = $bus->type->value;
        $this->features = $bus->features ?? [];
        $this->brand = (string) $bus->brand;
        $this->model = (string) $bus->model;
        $this->year = (string) $bus->year;
        $this->status = $bus->status->value;
        $this->depot_id = $bus->depot_id;
        $this->notes = (string) $bus->notes;
        $this->showForm = true;
    }

    public function save(): void
    {
        $this->authorizeManage();
        $this->plate = Str::upper(trim((string) preg_replace('/\s+/', ' ', $this->plate)));
        $companyId = CompanyScope::currentCompanyId();

        $this->validate([
            'number' => ['required', 'string', 'max:20', Rule::unique('buses', 'number')->where('company_id', $companyId)->ignore($this->editingId)],
            'plate' => ['required', 'string', 'max:30', Rule::unique('buses', 'plate')->ignore($this->editingId)],
            'capacity' => ['required', 'integer', 'between:10,200'],
            'category' => ['required', Rule::enum(BusCategory::class)],
            'type' => ['required', Rule::enum(BusType::class)],
            'features' => ['array'],
            'features.*' => [Rule::enum(BusFeature::class)],
            'brand' => ['nullable', 'string', 'max:40'],
            'model' => ['nullable', 'string', 'max:40'],
            'year' => ['nullable', 'integer', 'between:1980,'.(now()->year + 1)],
            'status' => ['required', Rule::enum(BusStatus::class)],
            'depot_id' => ['nullable', Rule::exists('depots', 'id')->where('company_id', $companyId)],
            'notes' => ['nullable', 'string', 'max:500'],
        ], attributes: ['number' => 'numéro', 'plate' => 'immatriculation', 'capacity' => 'capacité', 'category' => 'gamme', 'type' => 'type', 'brand' => 'marque', 'model' => 'modèle', 'year' => 'année', 'depot_id' => 'dépôt']);

        $bus = Bus::query()->updateOrCreate(['id' => $this->editingId], [
            'number' => $this->number,
            'plate' => $this->plate,
            'capacity' => (int) $this->capacity,
            'category' => $this->category,
            'type' => $this->type,
            'features' => array_values(array_filter(array_map(fn (BusFeature $feature): ?string => in_array($feature->value, $this->features, true) ? $feature->value : null, BusFeature::cases()))),
            'brand' => trim($this->brand) ?: null,
            'model' => trim($this->model) ?: null,
            'year' => $this->year !== '' ? (int) $this->year : null,
            'status' => $this->status,
            'depot_id' => $this->depot_id,
            'notes' => $this->notes ?: null,
        ]);

        $this->showForm = false;
        $this->notify($this->editingId ? "Bus {$bus->number} mis à jour." : "Bus {$bus->number} ajouté.");
    }

    public function delete(int $busId): void
    {
        $this->authorizeManage();
        $bus = Bus::query()->findOrFail($busId);
        $bus->delete();
        $this->notify("Bus {$bus->number} supprimé.");
    }

    public function render(): View
    {
        $counts = Bus::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return view('livewire.company.buses-table', [
            'buses' => Bus::query()
                ->with('depot')
                ->when($this->statusFilter !== '', fn ($query) => $query->where('status', $this->statusFilter))
                ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query
                    ->whereRaw('lower(number) like ?', [$this->searchTerm()])
                    ->orWhereRaw('lower(plate) like ?', [$this->searchTerm()])))
                ->orderByRaw('length(number), number')
                ->paginate(20),
            'counts' => $counts,
            'total' => (int) $counts->sum(),
            'categories' => collect(Offer::ordered())->mapWithKeys(fn (Offer $offer): array => [$offer->value => $offer->label()])->all(),
            'types' => BusType::options(),
            'featureOptions' => BusFeature::options(),
            'statuses' => BusStatus::options(),
            'depots' => Depot::query()->orderBy('name')->pluck('name', 'id')->all(),
        ]);
    }
}

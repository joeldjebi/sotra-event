<?php

namespace App\Livewire\Company;

use App\Enums\BusCategory;
use App\Enums\BusFeature;
use App\Enums\BusStatus;
use App\Enums\BusType;
use App\Enums\MissionStatus;
use App\Enums\Offer;
use App\Enums\Permission;
use App\Enums\StaffRole;
use App\Imports\BusesImport;
use App\Livewire\Concerns\HandlesImport;
use App\Livewire\Concerns\ManagesRecords;
use App\Models\Bus;
use App\Models\Company;
use App\Models\Depot;
use App\Models\Mission;
use App\Models\Scopes\CompanyScope;
use App\Models\Staff;
use App\Services\Operations\MissionAssignment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Espace compagnie · Exploitation · Bus (flotte) : numéro, immatriculation, places, gamme (offre assurée), type de
 * véhicule, équipements, marque, modèle, année, statut et dépôt.
 *
 * Aussi ouvert à l'admin ACCES TRANS (Compagnies › Flotte) pour renseigner la flotte d'une compagnie.
 */
class BusesTable extends Component
{
    use HandlesImport, ManagesRecords;

    /** Compagnie gérée : la sienne pour un utilisateur de compagnie, celle choisie pour l'admin. */
    #[Locked]
    public int $companyId;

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
        return $this->managedByAdmin() ? Permission::CompaniesManage : Permission::FleetView;
    }

    protected function managePermission(): Permission
    {
        return $this->managedByAdmin() ? Permission::CompaniesManage : Permission::FleetManage;
    }

    protected function importCompanyId(): int
    {
        return $this->companyId;
    }

    public function mount(?int $companyId = null): void
    {
        $this->companyId = CompanyScope::currentCompanyId() ?? $companyId ?? abort(404);
        Company::query()->findOrFail($this->companyId);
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
        $bus = $this->buses()->findOrFail($busId);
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
        $companyId = $this->companyId;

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

        if ($this->editingId !== null) {
            $this->buses()->findOrFail($this->editingId);
        }

        $bus = Bus::query()->updateOrCreate(['id' => $this->editingId], [
            'company_id' => $this->companyId,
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

    /**
     * Équipage habituel du bus (chauffeur ou convoyeur), enregistré dès le choix. Un membre déjà rattaché à un autre
     * bus y est retiré : il ne suit qu'un seul bus. Il est aussi placé sur les départs à venir déjà affectés à ce bus
     * (sans équipier, ou avec l'ancien équipier habituel) : le convoyeur voit aussitôt ses missions dans l'app pro.
     */
    public function setCrew(int $busId, string $field, ?string $value, MissionAssignment $assignment): void
    {
        $this->authorizeManage();
        abort_unless(in_array($field, ['driver_id', 'conveyor_id'], true), 400);
        $bus = $this->buses()->findOrFail($busId);
        $staffId = $value === null || $value === '' ? null : (int) $value;
        $staff = null;
        $previousBus = null;

        if ($staffId !== null) {
            $role = $field === 'driver_id' ? StaffRole::Driver : StaffRole::Conveyor;
            $staff = Staff::query()->withoutGlobalScopes()->where('company_id', $this->companyId)->where('role', $role)->where('is_active', true)->find($staffId);

            if ($staff === null) {
                $this->notify("Choisissez un {$role->label()} actif de la compagnie.", 'danger');

                return;
            }

            $previousBus = $this->buses()->where($field, $staffId)->whereKeyNot($bus->id)->first();
            $previousBus?->update([$field => null]);
        }

        $previousStaffId = $bus->{$field};
        $bus->update([$field => $staffId]);
        $missions = $staffId === null ? 0 : $this->applyCrewToUpcomingMissions($bus, $field, $staffId, $previousStaffId, $assignment);
        $onMissions = $missions > 0
            ? " Ajouté à {$missions} départ(s) à venir de ce bus."
            : ' Aucun départ à venir n\'utilise encore ce bus : il n\'a donc pas de mission pour l\'instant. Placez le bus sur des départs (« Plan de transport et affectations ») et il les suivra.';

        $this->notify(match (true) {
            $staff === null => "Bus {$bus->number} : équipage retiré.",
            $previousBus !== null => "{$staff->fullName()} passe du bus {$previousBus->number} au bus {$bus->number}.{$onMissions}",
            default => "{$staff->fullName()} est rattaché au bus {$bus->number}.{$onMissions}",
        });
    }

    /**
     * Place le nouvel équipier habituel sur les départs à venir (planifiés) déjà affectés au bus, à la place d'un
     * équipier manquant ou de l'ancien équipier habituel. Chaque changement est historisé.
     */
    private function applyCrewToUpcomingMissions(Bus $bus, string $field, int $staffId, ?int $previousStaffId, MissionAssignment $assignment): int
    {
        $missions = Mission::query()
            ->where('bus_id', $bus->id)
            ->where('status', MissionStatus::Planned)
            ->where('planned_departure_at', '>=', now()->subHours(2))
            ->where(fn ($query) => $query->whereNull($field)->when($previousStaffId !== null, fn ($query) => $query->orWhere($field, $previousStaffId)))
            ->get();
        $updated = 0;

        foreach ($missions as $mission) {
            try {
                $assignment->assign($mission, [$field => $staffId]);
                $updated++;
            } catch (ValidationException) {
                // Déjà sur un autre départ du même sens : ce départ garde son équipier.
            }
        }

        return $updated;
    }

    public function delete(int $busId): void
    {
        $this->authorizeManage();
        $bus = $this->buses()->findOrFail($busId);
        $bus->delete();
        $this->notify("Bus {$bus->number} supprimé.");
    }

    /**
     * @return Builder<Bus>
     */
    private function buses(): Builder
    {
        return Bus::query()->where('company_id', $this->companyId);
    }

    /**
     * Utilisateur ACCES TRANS (sans compagnie) : gère la flotte de la compagnie choisie.
     */
    private function managedByAdmin(): bool
    {
        return CompanyScope::currentCompanyId() === null;
    }

    public function render(): View
    {
        $counts = $this->buses()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return view('livewire.company.buses-table', [
            'company' => Company::query()->findOrFail($this->companyId),
            'managedByAdmin' => $this->managedByAdmin(),
            'buses' => $this->buses()
                ->with(['depot', 'driver', 'conveyor'])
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
            'driverOptions' => Staff::query()->where('company_id', $this->companyId)->where('role', StaffRole::Driver)->where('is_active', true)->orderBy('last_name')->get(),
            'conveyorOptions' => Staff::query()->where('company_id', $this->companyId)->where('role', StaffRole::Conveyor)->where('is_active', true)->orderBy('last_name')->get(),
            'depots' => Depot::query()->where('company_id', $this->companyId)->orderBy('name')->pluck('name', 'id')->all(),
        ]);
    }
}

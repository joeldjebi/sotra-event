<div>
    @if ($managedByAdmin)
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-title-3">{{ $company->name }}</h2>
                <p class="text-[13px] text-ink-secondary">Flotte renseignée par ACCES TRANS pour le compte de la compagnie.</p>
            </div>
            <x-ui.button variant="secondary" size="sm" :href="route('admin.companies')">Retour aux compagnies</x-ui.button>
        </div>
    @endif

    <div class="mb-6 grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5">
        <button type="button" wire:click="$set('statusFilter', '')" aria-pressed="{{ $statusFilter === '' ? 'true' : 'false' }}" @class(['col-span-2 rounded-[var(--radius-card)] p-4 text-left transition duration-200 active:scale-[0.98] sm:col-span-1', 'bg-inverse text-on-inverse shadow-[0_4px_16px_rgb(15_27_45/0.18)]' => $statusFilter === '', 'bg-surface shadow-[var(--shadow-card)] ring-1 ring-hairline hover:bg-fill-subtle' => $statusFilter !== ''])>
            <p @class(['text-footnote font-semibold', 'opacity-70' => $statusFilter === '', 'text-ink-secondary' => $statusFilter !== ''])>Toute la flotte</p>
            <p class="mt-1.5 font-rounded text-[30px] leading-none font-semibold tracking-[-0.02em] tabular-nums">{{ $total }}</p>
        </button>
        @foreach ($statuses as $value => $label)
            <button type="button" wire:key="status-{{ $value }}" wire:click="$set('statusFilter', '{{ $value }}')" aria-pressed="{{ $statusFilter === $value ? 'true' : 'false' }}" @class(['rounded-[var(--radius-card)] p-4 text-left transition duration-200 active:scale-[0.98]', 'bg-inverse text-on-inverse shadow-[0_4px_16px_rgb(15_27_45/0.18)]' => $statusFilter === $value, 'bg-surface shadow-[var(--shadow-card)] ring-1 ring-hairline hover:bg-fill-subtle' => $statusFilter !== $value])>
                <p @class(['text-footnote font-semibold', 'opacity-70' => $statusFilter === $value, 'text-ink-secondary' => $statusFilter !== $value])>{{ $label }}</p>
                <p class="mt-1.5 font-rounded text-[30px] leading-none font-semibold tracking-[-0.02em] tabular-nums">{{ (int) ($counts[$value] ?? 0) }}</p>
            </button>
        @endforeach
    </div>

    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <x-ui.search wire:model.live.debounce.300ms="search" placeholder="Numéro ou immatriculation" />
        <div class="flex gap-2">
            @if ($this->canManage())
                <x-ui.button variant="secondary" type="button" wire:click="openImport" icon="document">Importer</x-ui.button>
                <x-ui.button type="button" wire:click="create" icon="bus">Nouveau bus</x-ui.button>
            @endif
        </div>
    </div>

    <x-ui.table>
        <x-slot:head>
            <th>Bus</th>
            <th>Immatriculation</th>
            <th class="text-right">Places</th>
            <th>Gamme</th>
            <th>Type & équipements</th>
            <th>Convoyeur habituel</th>
            <th>Chauffeur habituel</th>
            <th>Dépôt</th>
            <th>Statut</th>
            <th></th>
        </x-slot:head>

        @forelse ($buses as $bus)
            <tr wire:key="bus-{{ $bus->id }}" class="hover:bg-fill-subtle">
                <td>
                    <p class="font-semibold">Bus {{ $bus->number }}</p>
                    @if ($bus->vehicleDescription())
                        <p class="text-[12px] text-ink-secondary">{{ $bus->vehicleDescription() }}</p>
                    @endif
                </td>
                <td class="font-mono text-[13px]">{{ $bus->plate }}</td>
                <td class="text-right tabular-nums">{{ $bus->capacity }}</td>
                <td><x-ui.badge :tone="$bus->category->value === 'standard' ? 'neutral' : 'brand'">{{ $bus->category->label() }}</x-ui.badge></td>
                <td>
                    <p class="text-[14px]">{{ $bus->type->label() }}</p>
                    @if ($bus->featureLabels() !== [])
                        <p class="text-[12px] text-ink-secondary">{{ implode(' · ', $bus->featureLabels()) }}</p>
                    @endif
                </td>
                @foreach (['conveyor_id' => [$conveyorOptions, $bus->conveyor, 'Aucun convoyeur'], 'driver_id' => [$driverOptions, $bus->driver, 'Aucun chauffeur']] as $field => [$crewOptions, $current, $none])
                    <td class="min-w-44" wire:key="bus-{{ $bus->id }}-{{ $field }}">
                        @if ($this->canManage())
                            <select wire:change="setCrew({{ $bus->id }}, '{{ $field }}', $event.target.value)" aria-label="{{ $field === 'conveyor_id' ? 'Convoyeur habituel' : 'Chauffeur habituel' }} du bus {{ $bus->number }}"
                                    class="ui-field h-9 w-full cursor-pointer rounded-[9px] px-2.5 text-[13px]">
                                <option value="">{{ $none }}</option>
                                @foreach ($crewOptions as $member)
                                    <option value="{{ $member->id }}" @selected($bus->{$field} === $member->id) wire:key="bus-{{ $bus->id }}-{{ $field }}-{{ $member->id }}">{{ $member->fullName() }}</option>
                                @endforeach
                            </select>
                        @else
                            <span class="text-ink-secondary">{{ $current?->fullName() ?? '—' }}</span>
                        @endif
                    </td>
                @endforeach
                <td class="text-ink-secondary">{{ $bus->depot?->name ?? '—' }}</td>
                <td><x-ui.badge :tone="$bus->status->tone()">{{ $bus->status->label() }}</x-ui.badge></td>
                <td class="text-right whitespace-nowrap">
                    @if ($this->canManage())
                    <x-ui.button variant="ghost" size="sm" type="button" wire:click="delete({{ $bus->id }})" wire:confirm="Supprimer le bus {{ $bus->number }} ? Préférez le statut « Hors service » s'il a déjà roulé.">Supprimer</x-ui.button>
                    <x-ui.button variant="secondary" size="sm" type="button" wire:click="edit({{ $bus->id }})">Modifier</x-ui.button>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="10"><x-ui.empty-state icon="bus" title="Aucun bus" :description="$this->canManage() ? 'Ajoutez vos bus un par un ou importez toute la flotte depuis un fichier Excel.' : 'La direction de l\'exploitation n\'a pas encore enregistré de bus.'" /></td></tr>
        @endforelse

        @if ($buses->hasPages())
            <x-slot:footer>{{ $buses->links() }}</x-slot:footer>
        @endif
    </x-ui.table>

    <x-ui.sheet model="showForm" :title="$editingId ? 'Modifier le bus' : 'Nouveau bus'">
        <form id="bus-form" wire:submit="save" class="space-y-4">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.input label="Numéro de parc" name="number" wire:model="number" placeholder="12" />
                <x-ui.input label="Immatriculation" name="plate" wire:model="plate" placeholder="1234 AB 01" />
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.input label="Places" name="capacity" type="number" min="10" max="200" wire:model="capacity" />
                <x-ui.select label="Gamme" name="category" wire:model="category" :options="$categories" />
            </div>
            <x-ui.select label="Type de véhicule" name="type" wire:model="type" :options="$types" />
            <div>
                <p class="mb-1 text-[13px] font-medium text-ink-secondary">Équipements</p>
                <div class="grid grid-cols-2 gap-x-4">
                    @foreach ($featureOptions as $value => $label)
                        <x-ui.checkbox wire:key="feature-{{ $value }}" :label="$label" value="{{ $value }}" wire:model="features" />
                    @endforeach
                </div>
                @error('features.*') <p class="mt-1 text-[12px] text-danger">{{ $message }}</p> @enderror
            </div>
            <div class="grid gap-4 sm:grid-cols-3">
                <x-ui.input label="Marque" name="brand" wire:model="brand" placeholder="Mercedes" />
                <x-ui.input label="Modèle" name="model" wire:model="model" placeholder="Citaro" />
                <x-ui.input label="Année" name="year" type="number" min="1980" wire:model="year" placeholder="2019" />
            </div>
            <x-ui.select label="Statut" name="status" wire:model="status" :options="$statuses" />
            <x-ui.select label="Dépôt" name="depot_id" wire:model="depot_id" :options="$depots" placeholder="Aucun" />
            <x-ui.textarea label="Notes" name="notes" wire:model="notes" />
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="bus-form">Enregistrer</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>

    <x-ui.import-sheet title="Importer la flotte" columns="numero · immatriculation · capacite · gamme · statut · depot · type · equipements · marque · modele · annee" />
</div>

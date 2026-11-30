<div>
    <x-ui.table>
        <x-slot:head>
            <th class="w-20">Ordre</th>
            <th>Offre</th>
            <th class="text-right">Événements</th>
            <th>Statut</th>
            <th></th>
        </x-slot:head>

        @foreach ($settings as $setting)
            <tr wire:key="offer-{{ $setting->id }}" class="hover:bg-fill-subtle">
                <td class="tabular-nums text-ink-secondary">{{ $setting->position }}</td>
                <td>
                    <p class="font-medium">{{ $setting->name }}</p>
                    <p class="text-[13px] text-ink-secondary">{{ $setting->description }}</p>
                    <p class="font-mono text-[12px] text-ink-tertiary">{{ $setting->code->value }}</p>
                </td>
                <td class="text-right tabular-nums">{{ $eventCounts[$setting->code->value] ?? 0 }}</td>
                <td><x-ui.badge :tone="$setting->is_active ? 'success' : 'neutral'">{{ $setting->is_active ? 'Active' : 'Désactivée' }}</x-ui.badge></td>
                <td class="text-right whitespace-nowrap">
                    <x-ui.button variant="secondary" size="sm" type="button" wire:click="edit({{ $setting->id }})">Modifier</x-ui.button>
                </td>
            </tr>
        @endforeach
    </x-ui.table>

    <x-ui.sheet model="showForm" title="Modifier l'offre" subtitle="Affichée dans l'éditeur d'événement, sur le site et dans les applications.">
        <form id="offer-form" wire:submit="save" class="space-y-4">
            <x-ui.input label="Nom affiché" name="name" wire:model="name" placeholder="Premium" />
            <x-ui.input label="Description" name="description" wire:model="description" placeholder="Plus de confort à bord" hint="Une phrase courte : ce que l'offre apporte au spectateur." />
            <x-ui.input label="Ordre d'affichage" name="position" type="number" min="0" wire:model="position" hint="Les plus petits numéros s'affichent en premier." />
            <x-ui.switch label="Active" wire:model="is_active" description="Désactivée : plus proposée pour un nouvel événement. Les événements qui l'ont déjà la gardent." />
            @error('is_active') <p class="text-[13px] text-danger">{{ $message }}</p> @enderror
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="offer-form">Enregistrer</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>
</div>

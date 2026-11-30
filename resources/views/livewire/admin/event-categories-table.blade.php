<div>
    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <x-ui.search wire:model.live.debounce.300ms="search" placeholder="Rechercher une catégorie" />
        <x-ui.button wire:click="create" type="button" icon="sparkles">Nouvelle catégorie</x-ui.button>
    </div>

    <x-ui.table>
        <x-slot:head>
            <th class="w-20">Ordre</th>
            <th>Catégorie</th>
            <th class="text-right">Événements</th>
            <th>Statut</th>
            <th></th>
        </x-slot:head>

        @forelse ($categories as $category)
            <tr wire:key="category-{{ $category->id }}" class="hover:bg-fill-subtle">
                <td class="tabular-nums text-ink-secondary">{{ $category->position }}</td>
                <td>
                    <p class="font-medium">{{ $category->name }}</p>
                    <p class="font-mono text-[12px] text-ink-tertiary">{{ $category->slug }}</p>
                </td>
                <td class="text-right tabular-nums">{{ $category->events_count }}</td>
                <td><x-ui.badge :tone="$category->is_active ? 'success' : 'neutral'">{{ $category->is_active ? 'Active' : 'Désactivée' }}</x-ui.badge></td>
                <td class="text-right whitespace-nowrap">
                    @if ($category->events_count === 0)
                        <x-ui.button variant="ghost" size="sm" type="button" wire:click="delete({{ $category->id }})" wire:confirm="Supprimer la catégorie {{ $category->name }} ?">Supprimer</x-ui.button>
                    @else
                        <x-ui.button variant="ghost" size="sm" type="button" wire:click="toggleActive({{ $category->id }})">{{ $category->is_active ? 'Désactiver' : 'Réactiver' }}</x-ui.button>
                    @endif
                    <x-ui.button variant="secondary" size="sm" type="button" wire:click="edit({{ $category->id }})">Modifier</x-ui.button>
                </td>
            </tr>
        @empty
            <tr><td colspan="5"><x-ui.empty-state icon="tag" title="Aucune catégorie" description="Créez les catégories d'événements : concert, football, festival…" /></td></tr>
        @endforelse

        @if ($categories->hasPages())
            <x-slot:footer>{{ $categories->links() }}</x-slot:footer>
        @endif
    </x-ui.table>

    <x-ui.sheet model="showForm" :title="$editingId ? 'Modifier la catégorie' : 'Nouvelle catégorie'" subtitle="Affichée dans les applications pour filtrer les événements.">
        <form id="category-form" wire:submit="save" class="space-y-4">
            <x-ui.input label="Nom" name="name" wire:model="name" placeholder="Concert" />
            <x-ui.input label="Ordre d'affichage" name="position" type="number" min="0" wire:model="position" hint="Les plus petits numéros s'affichent en premier." />
            <x-ui.switch label="Active" wire:model="is_active" description="Désactivée : plus proposée pour un nouvel événement ni dans les applications." />
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="category-form">Enregistrer</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>
</div>

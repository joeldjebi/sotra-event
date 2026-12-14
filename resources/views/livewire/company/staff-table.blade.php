<div>
    @if ($issuedCredentials)
        <div class="mb-5 rounded-[var(--radius-card)] bg-surface p-4 shadow-[var(--shadow-card)] ring-1 ring-hairline sm:p-5" role="status">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-[15px] font-semibold">Invitation à l'app pro pour {{ $issuedCredentials['name'] }}</p>
                    @if ($issuedCredentials['sms_sent'])
                        <p class="text-[13px] text-ink-secondary">SMS envoyé au {{ $issuedCredentials['phone'] }} : il se connecte à l'app ACCES TRANS Pro (ou sur /pro) avec ce numéro, un code lui est envoyé par SMS. Aucun mot de passe.</p>
                    @else
                        <p class="text-[13px] text-danger">Le SMS n'a pas pu partir : prévenez-le par téléphone. Il se connecte à l'app ACCES TRANS Pro avec le numéro {{ $issuedCredentials['phone'] }}, un code lui sera envoyé par SMS.</p>
                    @endif
                </div>
                <x-ui.button variant="secondary" size="sm" type="button" wire:click="dismissCredentials">OK</x-ui.button>
            </div>
        </div>
    @endif

    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-3">
            <x-ui.search wire:model.live.debounce.300ms="search" placeholder="Nom, téléphone ou matricule" />
            <x-ui.segmented label="Filtrer par fonction">
                <x-ui.segment :active="$roleFilter === ''" wire:click="$set('roleFilter', '')">Tous <span class="font-normal text-ink-tertiary tabular-nums">{{ $counts->sum() }}</span></x-ui.segment>
                @foreach ($roles as $value => $label)
                    <x-ui.segment wire:key="role-filter-{{ $value }}" :active="$roleFilter === $value" wire:click="$set('roleFilter', '{{ $value }}')">{{ $label }}s <span class="font-normal text-ink-tertiary tabular-nums">{{ (int) ($counts[$value] ?? 0) }}</span></x-ui.segment>
                @endforeach
            </x-ui.segmented>
        </div>
        <div class="flex gap-2">
            @if ($this->canManage())
                <x-ui.button variant="secondary" type="button" wire:click="openImport" icon="document">Importer</x-ui.button>
                <x-ui.button type="button" wire:click="create" icon="id-card">Nouveau membre</x-ui.button>
            @endif
        </div>
    </div>

    <x-ui.table>
        <x-slot:head>
            <th>Nom</th>
            <th>Fonction</th>
            <th>Téléphone</th>
            <th>Matricule</th>
            <th>Équipe</th>
            <th>Accès mobile</th>
            <th></th>
        </x-slot:head>
        @forelse ($members as $member)
            <tr wire:key="staff-{{ $member->id }}" @class(['hover:bg-fill-subtle', 'opacity-55' => ! $member->is_active])>
                <td class="font-medium">{{ $member->fullName() }}</td>
                <td><x-ui.badge>{{ $member->role->label() }}</x-ui.badge></td>
                <td class="font-mono text-[13px]">{{ $member->phone }}</td>
                <td class="text-ink-secondary">{{ $member->employee_number ?? '—' }}</td>
                <td class="text-ink-secondary">{{ $member->techTeam?->code ?? '—' }}</td>
                <td>
                    @if (! $member->is_active)
                        <x-ui.badge>Désactivé</x-ui.badge>
                    @elseif (! $member->role->canSignIn())
                        <span class="text-[13px] text-ink-tertiary">Sans compte</span>
                    @elseif ($member->last_login_at === null)
                        <x-ui.badge tone="warning" title="Invité par SMS, pas encore connecté à l'app pro">Jamais connecté</x-ui.badge>
                    @else
                        <x-ui.badge tone="success" :title="'Dernière connexion '.$member->last_login_at->diffForHumans()">Actif</x-ui.badge>
                    @endif
                </td>
                <td class="text-right">
                    @if ($this->canManage())
                        <div class="flex justify-end gap-2">
                            @if ($member->is_active && $member->role->canSignIn())
                                <x-ui.button variant="secondary" size="sm" type="button" wire:click="resendInvitation({{ $member->id }})">Renvoyer l'invitation</x-ui.button>
                            @endif
                            <x-ui.button variant="secondary" size="sm" type="button" wire:click="edit({{ $member->id }})">Modifier</x-ui.button>
                        </div>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="7"><x-ui.empty-state icon="id-card" title="Aucun membre du personnel" :description="$this->canManage() ? 'Ajoutez vos chauffeurs, convoyeurs et techniciens, ou importez-les depuis Excel.' : 'La direction de l\'exploitation n\'a pas encore enregistré de personnel.'" /></td></tr>
        @endforelse
        @if ($members->hasPages())
            <x-slot:footer>{{ $members->links() }}</x-slot:footer>
        @endif
    </x-ui.table>

    <x-ui.sheet model="showForm" :title="$editingId ? 'Modifier le membre' : 'Nouveau membre'" subtitle="Convoyeurs et techniciens se connectent à l’app pro avec ce téléphone : un code leur est envoyé par SMS à chaque connexion, sans mot de passe.">
        <form id="staff-form" wire:submit="save" class="space-y-4">
            <x-ui.select label="Fonction" name="role" wire:model.live="role" :options="$roles" />
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.input label="Prénom" name="first_name" wire:model="first_name" />
                <x-ui.input label="Nom" name="last_name" wire:model="last_name" />
            </div>
            <x-ui.input label="Téléphone" name="phone" wire:model="phone" placeholder="07 00 00 00 01" />
            <x-ui.input label="Matricule" name="employee_number" wire:model="employee_number" />
            @if ($role === 'technicien')
                <x-ui.select label="Équipe technique" name="tech_team_id" wire:model="tech_team_id" :options="$teams" placeholder="Aucune" />
            @endif
            @if ($role !== 'chauffeur')
                <p class="rounded-xl bg-fill px-4 py-3 text-[13px] text-ink-secondary">À l'enregistrement, il reçoit un SMS d'invitation : il se connecte à l'app pro avec ce numéro, un code lui est envoyé par SMS. Aucun mot de passe à gérer.</p>
            @endif
            <x-ui.switch label="Actif" description="Désactiver coupe immédiatement l'accès aux apps mobiles." wire:model="is_active" />
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="staff-form">Enregistrer</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>

    <x-ui.import-sheet title="Importer le personnel" columns="fonction · prenom · nom · telephone · matricule" />
</div>

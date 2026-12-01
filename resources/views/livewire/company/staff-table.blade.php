<div>
    @if ($issuedCredentials)
        <div class="mb-5 rounded-[var(--radius-card)] bg-surface p-4 shadow-[var(--shadow-card)] ring-1 ring-hairline sm:p-5" role="status">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-[15px] font-semibold">Accès à l'app pro de {{ $issuedCredentials['name'] }}</p>
                    @if ($issuedCredentials['sms_sent'])
                        <p class="text-[13px] text-ink-secondary">Identifiant et mot de passe envoyés par SMS au {{ $issuedCredentials['phone'] }}. Il pourra changer son mot de passe dans l'application.</p>
                    @else
                        <p class="text-[13px] text-danger">Le SMS n'a pas pu partir : transmettez ces accès par téléphone. Le mot de passe ne sera plus affiché.</p>
                    @endif
                </div>
                <x-ui.button variant="secondary" size="sm" type="button" wire:click="dismissCredentials">{{ $issuedCredentials['sms_sent'] ? 'OK' : 'J’ai transmis les accès' }}</x-ui.button>
            </div>
            @unless ($issuedCredentials['sms_sent'])
                <dl class="mt-3 grid gap-2 text-[14px] sm:grid-cols-3">
                    <div><dt class="text-ink-tertiary">Application</dt><dd class="font-medium">ACCES TRANS Pro</dd></div>
                    <div><dt class="text-ink-tertiary">Téléphone</dt><dd class="font-mono font-medium">{{ $issuedCredentials['phone'] }}</dd></div>
                    <div><dt class="text-ink-tertiary">Mot de passe</dt><dd><code class="rounded-md bg-fill px-2 py-0.5 font-mono text-[15px] font-semibold select-all">{{ $issuedCredentials['password'] }}</code></dd></div>
                </dl>
            @endunless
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
                    @elseif ($member->password === null)
                        <x-ui.badge tone="warning">Sans mot de passe</x-ui.badge>
                    @elseif ($member->password_change_suggested)
                        <x-ui.badge title="Mot de passe reçu par SMS, pas encore changé (facultatif)">Mot de passe initial</x-ui.badge>
                    @else
                        <x-ui.badge tone="success">Actif</x-ui.badge>
                    @endif
                </td>
                <td class="text-right">
                    @if ($this->canManage())
                        <div class="flex justify-end gap-2">
                            @if ($member->is_active && $member->role->canSignIn())
                                <x-ui.button variant="secondary" size="sm" type="button" wire:click="changePassword({{ $member->id }})">Mot de passe</x-ui.button>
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

    <x-ui.sheet model="showForm" :title="$editingId ? 'Modifier le membre' : 'Nouveau membre'" subtitle="Convoyeurs et techniciens se connectent à l’app pro avec ce téléphone et un mot de passe de 8 chiffres, envoyé par SMS.">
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
                <div>
                    <div class="flex items-end gap-2">
                        <div class="min-w-0 flex-1">
                            <x-ui.input :label="$editingId ? 'Nouveau mot de passe (8 chiffres)' : 'Mot de passe (8 chiffres)'" name="password" wire:model="password" inputmode="numeric" maxlength="8" autocomplete="off" class="font-mono tracking-[0.2em]"
                                        :placeholder="$editingId ? 'Laisser vide pour le garder' : '8 chiffres'" />
                        </div>
                        <x-ui.button variant="secondary" type="button" wire:click="generatePassword" class="h-11">Générer</x-ui.button>
                    </div>
                    <p class="mt-1.5 px-0.5 text-footnote text-ink-tertiary">Envoyé par SMS avec l'identifiant. Il pourra le changer à la première connexion (facultatif).</p>
                </div>
            @endif
            <x-ui.switch label="Actif" description="Désactiver coupe immédiatement l'accès aux apps mobiles." wire:model="is_active" />
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="staff-form">Enregistrer</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>

    <x-ui.sheet model="showPassword" title="Nouveau mot de passe" subtitle="8 chiffres, envoyés par SMS avec l'identifiant. Ses appareils connectés seront déconnectés.">
        <form id="staff-password-form" wire:submit="savePassword" class="space-y-2">
            <div class="flex items-end gap-2">
                <div class="min-w-0 flex-1">
                    <x-ui.input label="Mot de passe (8 chiffres)" name="password" wire:model="password" inputmode="numeric" maxlength="8" autocomplete="off" class="font-mono tracking-[0.2em]" />
                </div>
                <x-ui.button variant="secondary" type="button" wire:click="generatePassword" class="h-11">Générer</x-ui.button>
            </div>
        </form>
        <x-slot:footer>
            <x-ui.button variant="secondary" type="button" x-on:click="open = false">Annuler</x-ui.button>
            <x-ui.button form="staff-password-form">Enregistrer et envoyer par SMS</x-ui.button>
        </x-slot:footer>
    </x-ui.sheet>

    <x-ui.import-sheet title="Importer le personnel" columns="fonction · prenom · nom · telephone · matricule" />
</div>

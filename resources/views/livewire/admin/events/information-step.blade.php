<x-ui.card>
    <form wire:submit="save">
        <fieldset class="space-y-8">
            @if ($hasOrders)
                <x-ui.alert tone="warning">Des Pass sont déjà vendus. Vos modifications s'appliquent aux prochaines ventes ; les Pass vendus gardent leur prix. Les spectateurs ne sont pas prévenus : pour un report ou une annulation qui les informe, utilisez « Annuler ou reporter ».</x-ui.alert>
            @endif
            @if ($eventRequest)
                <x-ui.alert tone="info">
                    Demande de {{ $eventRequest->promoter->name }}, préremplie. Lieu indiqué : {{ $eventRequest->venueLabel() }}.
                    @if ($eventRequest->expected_attendance) Public attendu : {{ number_format($eventRequest->expected_attendance, 0, ',', ' ') }}. @endif
                    @if ($eventRequest->desired_communes) Communes souhaitées : {{ $eventRequest->desired_communes }}. @endif
                    Choisissez la compagnie et vérifiez la commission : la demande sera acceptée à l'enregistrement.
                </x-ui.alert>
            @endif

            <section class="space-y-4">
                <x-ui.section-title title="Événement" />
                <div class="grid gap-4 sm:grid-cols-3">
                    <div class="sm:col-span-2"><x-ui.input label="Nom de l'événement" name="name" wire:model="name" placeholder="Concert au stade d'Ebimpé" /></div>
                    <x-ui.select label="Catégorie" name="event_category_id" wire:model="event_category_id" :options="$categories" placeholder="Choisir"
                                 hint="Absente ? Ajoutez-la dans Catégories." />
                </div>
                <x-ui.textarea label="Description (affichée aux spectateurs)" name="description" wire:model="description" />
                <x-ui.select label="Lieu" name="venue_id" wire:model="venue_id" :options="$venues" placeholder="Choisir un lieu"
                             hint="Absent de la liste ? Ajoutez-le dans Lieux." />
                <div class="grid gap-4 sm:grid-cols-4">
                    <x-ui.input label="Date" name="date" type="date" wire:model="date" />
                    <x-ui.input label="Heure de début" name="start_time" type="time" wire:model="start_time" />
                    <x-ui.input label="Fin prévue" name="end_time" type="time" wire:model="end_time" hint="Le lendemain si plus tôt que le début." />
                    <x-ui.input label="Ouverture des portes" name="doors_time" type="time" wire:model="doors_time" />
                </div>
                <x-ui.input label="Pass estimés" name="estimated_passes" type="number" min="1" wire:model="estimated_passes" hint="Indiqué à la compagnie avec la proposition." />
            </section>

            <section class="space-y-4">
                <x-ui.section-title title="Partenaires" />
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-ui.select label="Promoteur" name="promoter_id" wire:model.live="promoter_id" :options="$promoters" placeholder="Choisir un promoteur" />
                    <div>
                        <p class="mb-1.5 px-1 text-[13px] font-medium text-ink-secondary">Chef de projet transport</p>
                        @if ($transportLead)
                            <div class="rounded-[var(--radius-control)] bg-fill-subtle px-3 py-2.5 text-[14px] ring-1 ring-hairline">
                                <p class="font-medium">{{ $transportLead->name }}</p>
                                <p class="text-[12px] text-ink-secondary">{{ collect([$transportLead->phone, $transportLead->email])->filter()->join(' · ') }}</p>
                            </div>
                            <p class="mt-1 px-1 text-footnote text-ink-tertiary">Repris d'office du promoteur.</p>
                        @elseif ($promoter_id)
                            <p class="rounded-[var(--radius-control)] bg-warning-soft px-3 py-2.5 text-[13px] text-warning">Ce promoteur n'a pas encore de chef de projet transport : il doit en créer un dans « Mon équipe » avant que l'événement soit proposé.</p>
                        @else
                            <p class="px-1 text-[13px] text-ink-tertiary">Repris d'office du promoteur choisi.</p>
                        @endif
                        @error('transport_lead_id') <p class="mt-1 px-1 text-footnote text-danger">{{ $message }}</p> @enderror
                    </div>
                </div>
                <x-ui.select label="Compagnie de transport" name="company_id" wire:model.live="company_id" :options="$companies" placeholder="Choisir une compagnie"
                    :disabled="$companyLocked" :hint="$companyLocked ? 'Fixée : l\'événement a été proposé ou accepté par la compagnie.' : (count($companies) === 1 ? 'Seule compagnie active : choisie d\'office.' : (count($companies) > 1 ? 'Plusieurs compagnies actives : choisissez celle qui assure le transport.' : null))" />
            </section>

            <section class="space-y-4">
                <x-ui.section-title title="Taux" description="Figés sur chaque vente : un changement ne s'applique qu'aux ventes suivantes (RG-15)." />
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-ui.input label="Commission ACCES EVENT (%)" name="commission_rate" type="number" step="0.01" wire:model="commission_rate" />
                    <x-ui.input label="Frais de paiement client (%)" name="fee_rate" type="number" step="0.01" wire:model="fee_rate" />
                </div>
            </section>
        </fieldset>

            <div class="mt-8 flex justify-end">
                <x-ui.button>{{ $event ? 'Enregistrer' : 'Créer le brouillon' }}</x-ui.button>
            </div>
    </form>
</x-ui.card>

<div>
    <h1 class="text-large-title">Profil</h1>

    <form wire:submit="save" class="mt-6 space-y-4 rounded-[22px] bg-surface p-5 ring-1 ring-hairline">
        <div class="grid gap-4 sm:grid-cols-2">
            <x-ui.input label="Prénom" name="first_name" wire:model="first_name" />
            <x-ui.input label="Nom" name="last_name" wire:model="last_name" />
        </div>
        <div>
            <p class="text-[13px] font-medium text-ink-secondary">Téléphone</p>
            <p class="mt-1 text-[17px] font-medium">{{ $customer->phone }}</p>
            <p class="text-[13px] text-ink-tertiary">Votre numéro sert à vous connecter et à recevoir vos Pass.</p>
        </div>
        <div class="flex justify-end"><x-ui.button>Enregistrer</x-ui.button></div>
    </form>

    <nav class="mt-6 divide-y divide-separator overflow-hidden rounded-[18px] bg-surface text-[16px] ring-1 ring-hairline">
        <a href="{{ route('site.passes.index') }}" class="flex items-center justify-between px-4 py-3.5 hover:bg-fill-subtle">Mes Pass <x-ui.icon name="chevron-right" class="size-4 text-ink-tertiary" /></a>
        <a href="{{ route('site.complaints') }}" class="flex items-center justify-between px-4 py-3.5 hover:bg-fill-subtle">Mes réclamations <x-ui.icon name="chevron-right" class="size-4 text-ink-tertiary" /></a>
        <a href="{{ route('legal.terms') }}" class="flex items-center justify-between px-4 py-3.5 hover:bg-fill-subtle">Conditions générales de vente <x-ui.icon name="chevron-right" class="size-4 text-ink-tertiary" /></a>
    </nav>

    <x-ui.button variant="ghost" type="button" class="mt-6 w-full text-danger" wire:click="logout">Se déconnecter</x-ui.button>
    <p class="mt-3 text-center text-[13px]"><a href="{{ route('legal.account-deletion') }}" class="text-ink-tertiary underline-offset-2 hover:text-danger hover:underline">Supprimer mon compte</a></p>
</div>

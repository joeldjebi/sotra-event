<x-layouts.site title="Hors ligne">
    <div class="py-16 text-center">
        <div class="mx-auto grid size-16 place-items-center rounded-[20px] bg-fill text-ink-secondary">
            <svg class="size-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 8.8a15 15 0 0 1 4.2-2.6M9.5 5.2A15 15 0 0 1 22 8.8M5 12.5a10 10 0 0 1 3.1-2M12.6 9.6A10 10 0 0 1 19 12.5M8.5 16a5 5 0 0 1 7 0M12 20h.01M3 3l18 18"/></svg>
        </div>
        <h1 class="mt-5 text-title-1">Vous êtes hors ligne</h1>
        <p class="mx-auto mt-2 max-w-sm text-[15px] text-ink-secondary">Cette page n'est pas disponible sans connexion. Les Pass déjà ouverts restent accessibles dans « Mes Pass », QR compris.</p>
        <div class="mt-6 flex justify-center gap-3">
            <x-ui.button :href="route('site.passes.index')">Mes Pass</x-ui.button>
            <x-ui.button variant="secondary" type="button" onclick="location.reload()">Réessayer</x-ui.button>
        </div>
    </div>
</x-layouts.site>

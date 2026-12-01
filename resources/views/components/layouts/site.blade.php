@props(['title' => null, 'width' => 'max-w-2xl', 'back' => null])
@php
    $customer = auth('customer')->user();
    $tabs = [
        ['Événements', 'calendar', route('home'), request()->routeIs('home', 'site.events.*')],
        ['Mes Pass', 'ticket', route('site.passes.index'), request()->routeIs('site.passes.*', 'site.orders.*')],
        ['Mon trajet', 'map', route('site.trip'), request()->routeIs('site.trip')],
        ['Profil', 'users', route('site.account'), request()->routeIs('site.account', 'site.login')],
    ];
@endphp
<!DOCTYPE html>
<html lang="fr" class="h-full">
<head>
    @include('partials.head', ['title' => $title])
    {{-- Plateforme installable (PWA) : icône d'écran d'accueil, plein écran, Pass consultables hors ligne. --}}
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="apple-touch-icon" href="/pwa/apple-touch-icon.png">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="ACCES TRANS">
</head>
<body class="site-theme min-h-full bg-canvas pb-24 text-ink antialiased sm:pb-0"
      x-data="{ offline: ! navigator.onLine }" x-on:online.window="offline = false" x-on:offline.window="offline = true">
    {{-- Bandeau hors ligne --}}
    <div x-cloak x-show="offline" x-transition.opacity class="fixed inset-x-0 top-[env(safe-area-inset-top)] z-40 flex justify-center px-4 pt-2">
        <p class="rounded-full bg-ink px-4 py-1.5 text-[13px] font-medium text-canvas shadow-[var(--shadow-float)]">Hors ligne · vos Pass et leur QR restent valides</p>
    </div>
    <header class="sticky top-0 z-30 border-b border-hairline bg-canvas/75 pt-[env(safe-area-inset-top)] backdrop-blur-2xl backdrop-saturate-150">
        <div class="mx-auto flex h-14 max-w-5xl items-center justify-between gap-4 px-4 sm:px-6">
            <div class="flex items-center gap-2">
                @if ($back)
                    <a href="{{ $back }}" class="grid size-9 place-items-center rounded-full text-ink hover:bg-fill" aria-label="Retour">
                        <x-ui.icon name="chevron-right" class="size-5 rotate-180" />
                    </a>
                @endif
                <a href="{{ route('home') }}"><x-ui.logo /></a>
            </div>
            <nav class="hidden items-center gap-1 sm:flex" aria-label="Navigation principale">
                @foreach ($tabs as [$label, $icon, $url, $active])
                    <a href="{{ $url }}" wire:key="top-{{ $loop->index }}" @if ($active) aria-current="page" @endif @class(['rounded-full px-3.5 py-1.5 text-[14px] font-medium transition', 'bg-fill text-ink' => $active, 'text-ink-secondary hover:text-ink' => ! $active])>{{ $label }}</a>
                @endforeach
            </nav>
        </div>
    </header>

    <main class="mx-auto {{ $width }} min-w-0 overflow-x-clip px-4 py-6 sm:px-6 sm:py-10">
        @if (session('flash'))
            <x-ui.alert class="mb-5">{{ session('flash') }}</x-ui.alert>
        @endif
        {{ $slot }}
    </main>

    <footer class="mx-auto hidden max-w-5xl px-6 py-10 text-[13px] text-ink-tertiary sm:block">
        © {{ date('Y') }} ACCES EVENT · ACCES TRANS
        · <a href="{{ route('legal.terms') }}" class="hover:text-ink">CGV</a>
        · <a href="{{ route('legal.privacy') }}" class="hover:text-ink">Confidentialité</a>
        · <a href="{{ route('legal.notice') }}" class="hover:text-ink">Mentions légales</a>
        · <a href="{{ route('legal.account-deletion') }}" class="hover:text-ink">Supprimer mon compte</a>
        · <a href="{{ route('promoters.apply') }}" class="hover:text-ink">Devenir promoteur</a>
        · <a href="{{ route('login') }}" class="hover:text-ink">Espace professionnel</a>
    </footer>

    {{-- Barre d'onglets façon application (SP : Événements · Mes Pass · Mon trajet · Profil) --}}
    <nav class="fixed inset-x-0 bottom-0 z-30 border-t border-hairline bg-canvas/80 pb-[env(safe-area-inset-bottom)] backdrop-blur-2xl backdrop-saturate-150 sm:hidden" aria-label="Onglets">
        <div class="grid grid-cols-4">
            @foreach ($tabs as [$label, $icon, $url, $active])
                <a href="{{ $url }}" wire:key="tab-{{ $loop->index }}" @if ($active) aria-current="page" @endif @class(['flex flex-col items-center gap-0.5 pt-2 pb-1.5 text-[10px] font-medium tracking-[0.01em]', 'text-brand-text' => $active, 'text-ink-tertiary' => ! $active])>
                    <x-ui.icon :name="$icon" class="size-6" />
                    {{ $label }}
                </a>
            @endforeach
        </div>
    </nav>

    <x-ui.toasts />
    @livewireScripts
    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => {
                navigator.serviceWorker.register('/sw.js').then(() => navigator.serviceWorker.ready).then((registration) => {
                    @if (session('site_logged_out'))
                        registration.active?.postMessage({ type: 'clear-pages' });
                    @endif
                    // Garder pour l'usage hors ligne les pages signalées (ex. chaque Pass de « Mes Pass »).
                    const urls = [...document.querySelectorAll('[data-offline-keep]')].map((element) => element.getAttribute('href'));
                    if (urls.length) {
                        registration.active?.postMessage({ type: 'keep-pages', urls });
                    }
                }).catch(() => {});
            });
        }
    </script>
</body>
</html>

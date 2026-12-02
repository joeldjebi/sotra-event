{{--
    App convoyeur, version web (PWA) : coquille unique, l'interface est dessinée par resources/js/pro/app.js.
    Toutes les données passent par l'API pro (jeton Bearer), comme l'app mobile ; la page reste utilisable sans réseau.
--}}
<!DOCTYPE html>
<html lang="fr" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="color-scheme" content="light dark">
    <meta name="theme-color" content="#0f1b2d">
    <meta name="robots" content="noindex">
    <title>ACCES TRANS Pro · Convoyeur</title>
    <link rel="manifest" href="/pwa/pro.webmanifest">
    <link rel="apple-touch-icon" href="/pwa/apple-touch-icon.png">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="ACCES Pro">
    <script>
        (() => {
            const media = window.matchMedia('(prefers-color-scheme: dark)');
            const apply = () => { document.documentElement.dataset.theme = media.matches ? 'dark' : 'light'; };
            apply();
            media.addEventListener('change', apply);
        })();
    </script>
    @php
        $proConfig = [
            'version' => config('eventtrans.pro_web.version'),
            'breakdownSmsNumber' => config('eventtrans.pro_web.breakdown_sms_number'),
            'breakdownTypes' => array_map(fn (\App\Enums\BreakdownType $type): array => ['value' => $type->value, 'label' => $type->label()], \App\Enums\BreakdownType::cases()),
            'reasons' => collect(\App\Enums\ScanReason::cases())->mapWithKeys(fn (\App\Enums\ScanReason $reason): array => [$reason->value => $reason->label()])->all(),
        ];
    @endphp
    <script type="application/json" id="pro-config">{!! json_encode($proConfig, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    @vite(['resources/css/app.css', 'resources/js/pro/app.js'])
</head>
<body class="min-h-full bg-canvas text-ink antialiased">
    <div id="pro-app" class="mx-auto min-h-dvh max-w-xl">
        <div class="grid min-h-dvh place-items-center text-subheadline text-ink-secondary">Chargement…</div>
    </div>
    <noscript><p class="p-6 text-center">Activez JavaScript pour utiliser l'app convoyeur.</p></noscript>
</body>
</html>

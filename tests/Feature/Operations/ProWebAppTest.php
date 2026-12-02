<?php

use App\Enums\ScanReason;

it('sert l\'app convoyeur web, installable et ouverte à la caméra', function () {
    $response = $this->get('/pro')
        ->assertOk()
        ->assertSee('/pwa/pro.webmanifest', false)
        ->assertSee('id="pro-config"', false)
        ->assertSee('id="pro-app"', false);

    expect($response->headers->get('Permissions-Policy'))->toContain('camera=(self)')
        ->and(json_decode((string) file_get_contents(public_path('pwa/pro.webmanifest')), true))
        ->toMatchArray(['start_url' => '/pro', 'scope' => '/pro', 'display' => 'standalone']);
});

it('transmet à l\'app web les motifs de scan et les types de panne affichés au convoyeur', function () {
    $html = $this->get('/pro')->getContent();
    preg_match('/<script type="application\/json" id="pro-config">(.*?)<\/script>/s', (string) $html, $matches);
    $config = json_decode($matches[1], true);

    expect($config['reasons'])->toHaveKey(ScanReason::QrExpired->value, ScanReason::QrExpired->label())
        ->and(array_column($config['breakdownTypes'], 'value'))->toContain('moteur', 'pneu')
        ->and($config['version'])->toBe(config('eventtrans.pro_web.version'));
});

it('garde la caméra bloquée sur le reste du site', function () {
    expect($this->get('/')->headers->get('Permissions-Policy'))->toContain('camera=()');
});

it('garde la page de l\'app convoyeur pour l\'ouvrir sans réseau', function () {
    expect((string) file_get_contents(public_path('sw.js')))->toContain("url.pathname === '/pro'");
});

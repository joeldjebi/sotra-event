<?php

use App\Enums\Role;
use App\Support\PageDescriptions;
use Illuminate\Routing\Route as RouteInstance;
use Illuminate\Support\Facades\Route;

it('décrit chaque page du backoffice', function () {
    $pages = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RouteInstance $route) => in_array('GET', $route->methods(), true)
            && preg_match('/^(admin|company|promoter)\./', (string) $route->getName()) === 1
            && preg_match('/\.(pdf|xlsx|svg)$|justificatif|releve|statement|proof|promoters\.document|export|qr|quality\.report|reports\.sales|promoter\.application/', $route->uri().' '.$route->getName()) !== 1)
        ->map(fn (RouteInstance $route) => $route->getName())
        ->values();

    expect($pages)->not->toBeEmpty();

    foreach ($pages as $name) {
        expect(PageDescriptions::for($name))->not->toBeNull("Page sans description : {$name}");
    }

    expect(array_diff(array_keys(PageDescriptions::all()), $pages->all()))->toBe([]);
});

it('affiche la description sous le titre de la page', function () {
    $this->actingAs(userWithRole(Role::SuperAdmin))
        ->get('/admin/lieux')
        ->assertOk()
        ->assertSee(PageDescriptions::for('admin.venues'));
});

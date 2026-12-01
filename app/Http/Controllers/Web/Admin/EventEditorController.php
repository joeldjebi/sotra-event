<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Configuration d'un événement en 5 onglets (AD-01 à AD-04, puis bus et places par offre, facultatif), avec le
 * panneau de statut à droite.
 */
class EventEditorController extends Controller
{
    public const STEPS = [
        1 => 'Informations',
        2 => 'Points d\'embarquement',
        3 => 'Grille tarifaire',
        4 => 'Canaux & publication',
        5 => 'Bus et places',
    ];

    /**
     * Nouvel événement, éventuellement prérempli avec une demande de promoteur (?demande=).
     */
    public function create(Request $request): View
    {
        return view('admin.events.edit', [
            'event' => null,
            'step' => 1,
            'steps' => self::STEPS,
            'eventRequestId' => $request->integer('demande') ?: null,
        ]);
    }

    public function edit(Request $request, Event $event): View
    {
        $step = (int) $request->query('etape', 1);

        return view('admin.events.edit', [
            'event' => $event,
            'step' => array_key_exists($step, self::STEPS) ? $step : 1,
            'steps' => self::STEPS,
        ]);
    }

    /**
     * Annulation / report (AD-13).
     */
    public function disruption(Event $event): View
    {
        return view('admin.events.disruption', ['event' => $event]);
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Enums\EventStatus;
use App\Enums\SalesChannel;
use App\Http\Controllers\Controller;
use App\Models\EventCategory;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

#[Group('Événements', weight: 2)]
class CategoryController extends Controller
{
    /**
     * Catégories d'événements.
     *
     * Catégories actives, dans l'ordre défini par l'admin, avec le nombre d'événements en vente dans l'application.
     * Pour filtrer la liste : `GET /events?category=<id ou slug>`.
     *
     * @unauthenticated
     */
    public function index(): JsonResponse
    {
        $categories = EventCategory::query()
            ->where('is_active', true)
            ->withCount(['events as events_count' => fn (Builder $query) => $query
                ->withoutGlobalScopes()
                ->where('status', EventStatus::OnSale)
                ->where('ends_at', '>', now())
                ->whereJsonContains('channels', SalesChannel::App->value)])
            ->orderBy('position')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $categories->map(fn (EventCategory $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
                /** Nombre d'événements en vente dans l'application pour cette catégorie. */
                'events_count' => (int) $category->getAttribute('events_count'),
            ])->values(),
        ]);
    }
}
